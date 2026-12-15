<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Security\TemplateAttachmentVoter;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Audit S4: the attachments of a template have one role per verb (they were public to read, and open to every
 * logged in user to write and delete). The two template screens keep their own roles.
 */
class TemplateAttachmentVoterTest extends TestCase
{
    private const int TENANT = 1;
    private const int OTHER_TENANT = 2;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function verbs(): iterable
    {
        yield 'read' => [TemplateAttachmentVoter::READ, 'READ'];
        yield 'write' => [TemplateAttachmentVoter::WRITE, 'WRITE'];
        yield 'delete' => [TemplateAttachmentVoter::DELETE, 'DELETE'];
    }

    #[DataProvider('verbs')]
    public function testAGlobalTemplateNeedsTheRoleOfTheTemplateScreen(string $attribute, string $verb): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, null, ['ROLE_HERMES_TEMPLATE_ENTITYFILE_' . $verb]),
        );
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->vote($attribute, null, []));
    }

    #[DataProvider('verbs')]
    public function testAGlobalTemplateIsNotOpenedByThePersonalizedRoles(string $attribute, string $verb): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, null, ['ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_' . $verb]),
        );
    }

    #[DataProvider('verbs')]
    public function testATenantTemplateNeedsThePersonalizedRoleAndItsTenant(string $attribute, string $verb): void
    {
        $role = 'ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_' . $verb;

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($attribute, self::TENANT, [$role]));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->vote($attribute, self::OTHER_TENANT, [$role]));
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, self::TENANT, ['ROLE_HERMES_TEMPLATE_ENTITYFILE_' . $verb]),
        );
    }

    /**
     * A user without tenant that has the role ALL_TENANTS is an administrator of the whole application: it reaches the
     * templates of every tenant, with the role of the verb. Without the role, a missing tenant opens nothing.
     */
    #[DataProvider('verbs')]
    public function testOnlyAnAdministratorOfAllTenantsWithoutTenantReachesTheTemplatesOfEveryTenant(
        string $attribute,
        string $verb,
    ): void {
        $role = 'ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_' . $verb;
        $all = MultiTenantManager::ALL_TENANTS_ROLE;

        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, self::TENANT, [$role, $all], true, null),
        );
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->vote($attribute, self::TENANT, [$role], true, null));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->vote($attribute, self::TENANT, [], true, null));
        // the role does nothing for a user that has another tenant
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, self::TENANT + 1, [$role, $all]),
        );
    }

    public function testTheRolesOfTheOtherVerbsAndOfTheScreenAreNotEnough(): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(TemplateAttachmentVoter::READ, null, [
                'ROLE_HERMES_TEMPLATE_ENTITYFILE_WRITE',
                'ROLE_HERMES_TEMPLATE_ENTITYFILE_DELETE',
                'ROLE_HERMES_TEMPLATE_SHOW',
                'ROLE_HERMES_TEMPLATE_EDIT',
            ]),
        );
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(TemplateAttachmentVoter::DELETE, null, [
                'ROLE_HERMES_TEMPLATE_ENTITYFILE_READ',
                'ROLE_HERMES_TEMPLATE_ENTITYFILE_WRITE',
            ]),
        );
    }

    public function testAFileWhoseTemplateIsGoneIsRefused(): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(TemplateAttachmentVoter::READ, null, ['ROLE_HERMES_TEMPLATE_ENTITYFILE_READ'], false),
        );
    }

    /**
     * Reading and deleting are asked with the file, writing with the template: both are checked.
     *
     * @param array<string> $roles
     */
    private function vote(
        string $attribute,
        ?int $tenantId,
        array $roles,
        bool $templateExists = true,
        ?int $userTenant = self::TENANT,
    ): int {
        $template = new Template();
        $template->setTenantId($tenantId);

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => in_array($role, $roles, true),
        );
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($templateExists ? $template : null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $user = new class ($userTenant) implements UserInterface, MultiTenantInterface {
            public function __construct(private readonly ?int $tenantId)
            {
            }

            public function getTenantId(): ?int
            {
                return $this->tenantId;
            }

            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'user';
            }
        };
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        $voter = new TemplateAttachmentVoter($em, $security, Template::class);

        $asTemplate = $voter->vote($token, $template, [$attribute]);
        $file = (new EntityFile())->setEntityId(1)->setConfigName('attached_file');
        $asFile = $voter->vote($token, $file, [$attribute]);
        $this->assertSame($templateExists ? $asTemplate : VoterInterface::ACCESS_DENIED, $asFile);

        return $asFile;
    }

    public function testTheFileOfAnotherConfigurationIsNotTakenForTheFileOfATemplate(): void
    {
        $template = new Template();
        $em = $this->createStub(EntityManagerInterface::class);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($template);
        $em->method('getRepository')->willReturn($repository);
        $user = new class implements UserInterface {
            public function getRoles(): array
            {
                return ['ROLE_HERMES_TEMPLATE_ENTITYFILE_READ'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'user';
            }
        };
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $voter = new TemplateAttachmentVoter($em, $this->createStub(Security::class), Template::class);

        foreach (['mail_attached_file', null] as $config) {
            $file = (new EntityFile())->setEntityId(1)->setConfigName($config);
            $this->assertSame(
                VoterInterface::ACCESS_DENIED,
                $voter->vote($token, $file, [TemplateAttachmentVoter::READ]),
            );
        }
    }
}
