<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Security\MailAttachmentVoter;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Audit S4: the attachments of a mail have one role per verb, and the mail must belong to the tenant of the user.
 */
class MailAttachmentVoterTest extends TestCase
{
    private const int TENANT = 1;
    private const int OTHER_TENANT = 2;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function verbs(): iterable
    {
        yield 'read' => [MailAttachmentVoter::READ, 'ROLE_HERMES_MAIL_ENTITYFILE_READ'];
        yield 'write' => [MailAttachmentVoter::WRITE, 'ROLE_HERMES_MAIL_ENTITYFILE_WRITE'];
        yield 'delete' => [MailAttachmentVoter::DELETE, 'ROLE_HERMES_MAIL_ENTITYFILE_DELETE'];
    }

    #[DataProvider('verbs')]
    public function testTheRoleOfTheVerbIsNeeded(string $attribute, string $role): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, $this->newSubject($attribute, self::TENANT), [$role]),
        );
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, $this->newSubject($attribute, self::TENANT), []),
        );
    }

    public function testTheRolesOfTheOtherVerbsAndOfTheScreenAreNotEnough(): void
    {
        $others = [
            'ROLE_HERMES_MAIL_ENTITYFILE_WRITE',
            'ROLE_HERMES_MAIL_ENTITYFILE_DELETE',
            'ROLE_HERMES_MAIL_SHOW',
            'ROLE_HERMES_MAIL_EDIT',
        ];
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(MailAttachmentVoter::READ, $this->newSubject(MailAttachmentVoter::READ, 1), $others),
        );
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(
                MailAttachmentVoter::WRITE,
                $this->newSubject(MailAttachmentVoter::WRITE, 1),
                ['ROLE_HERMES_MAIL_ENTITYFILE_READ', 'ROLE_HERMES_MAIL_ENTITYFILE_DELETE', 'ROLE_HERMES_MAIL_EDIT'],
            ),
        );
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(
                MailAttachmentVoter::DELETE,
                $this->newSubject(MailAttachmentVoter::DELETE, 1),
                ['ROLE_HERMES_MAIL_ENTITYFILE_READ', 'ROLE_HERMES_MAIL_ENTITYFILE_WRITE'],
            ),
        );
    }

    #[DataProvider('verbs')]
    public function testTheMailOfAnotherTenantIsRefused(string $attribute, string $role): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, $this->newSubject($attribute, self::OTHER_TENANT), [$role]),
        );
    }

    #[DataProvider('verbs')]
    public function testTheTenantIsIgnoredWithoutTenantClass(string $attribute, string $role): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, $this->newSubject($attribute, self::OTHER_TENANT), [$role], false),
        );
    }

    /**
     * A user without tenant that has the role ALL_TENANTS is an administrator of the whole application: it reaches the
     * mails of every tenant, and the ones that have none.
     */
    #[DataProvider('verbs')]
    public function testAnAdministratorOfAllTenantsReachesTheMailsOfEveryTenant(string $attribute, string $role): void
    {
        $roles = [$role, MultiTenantManager::ALL_TENANTS_ROLE];

        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, $this->newSubject($attribute, self::OTHER_TENANT), $roles, true, null, null),
        );
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, $this->newSubject($attribute, self::TENANT), $roles, true, null, null),
        );
    }

    /**
     * A missing tenant alone opens nothing: without the role the user only reaches the mails that have none.
     */
    #[DataProvider('verbs')]
    public function testAUserWithoutTenantAndWithoutTheRoleOnlyReachesTheMailsWithoutTenant(
        string $attribute,
        string $role,
    ): void {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, $this->newSubject($attribute, self::TENANT), [$role], true, null, null),
        );
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote($attribute, new Mail(), [$role], true, null, null),
        );
    }

    /**
     * The role does not open the mails of the others to a user that has a tenant.
     */
    #[DataProvider('verbs')]
    public function testTheRoleAllTenantsDoesNothingForAUserThatHasATenant(string $attribute, string $role): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(
                $attribute,
                $this->newSubject($attribute, self::OTHER_TENANT),
                [$role, MultiTenantManager::ALL_TENANTS_ROLE],
            ),
        );
    }

    #[DataProvider('verbs')]
    public function testAUserWithoutTenantStillNeedsTheRoleOfTheVerb(string $attribute): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote($attribute, $this->newSubject($attribute, self::TENANT), [], true, null, null),
        );
    }

    public function testAUserThatIsNotMultiTenantIsTreatedAsWithoutTenantAndRaisesNoError(): void
    {
        $this->assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote(
                MailAttachmentVoter::READ,
                $this->newFile(self::OTHER_TENANT),
                ['ROLE_HERMES_MAIL_ENTITYFILE_READ', MultiTenantManager::ALL_TENANTS_ROLE],
                true,
                null,
                self::TENANT,
                false,
            ),
        );
    }

    public function testAFileOfAnotherConfigurationIsNotTakenForTheFileOfAMail(): void
    {
        foreach (['attached_file', null] as $config) {
            $file = (new EntityFile())->setEntityId(self::TENANT)->setConfigName($config);

            $this->assertSame(
                VoterInterface::ACCESS_DENIED,
                $this->vote(MailAttachmentVoter::READ, $file, ['ROLE_HERMES_MAIL_ENTITYFILE_READ']),
            );
        }
    }

    public function testAFileWhoseMailIsGoneIsRefusedWithATenant(): void
    {
        $file = $this->newFile(99);

        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(MailAttachmentVoter::READ, $file, ['ROLE_HERMES_MAIL_ENTITYFILE_READ'], true, null),
        );
    }

    private function newFile(int $entityId, string $config = 'mail_attached_file'): EntityFile
    {
        return (new EntityFile())->setEntityId($entityId)->setConfigName($config);
    }

    private function newSubject(string $attribute, int $tenantId): object
    {
        $mail = new Mail();
        $mail->setTenantId($tenantId);

        // reading and deleting are asked with the file, writing with the mail
        return $attribute === MailAttachmentVoter::WRITE ? $mail : $this->newFile($tenantId);
    }

    /**
     * @param array<string> $roles
     */
    private function vote(
        string $attribute,
        object $subject,
        array $roles,
        bool $multiTenant = true,
        ?Mail $mailOfTheFile = null,
        ?int $userTenant = self::TENANT,
        bool $multiTenantUser = true,
    ): int {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => in_array($role, $roles, true),
        );

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(function (mixed $id) use ($mailOfTheFile): ?Mail {
            if ($mailOfTheFile !== null || $id === 99) {
                return $mailOfTheFile;
            }
            $mail = new Mail();
            $mail->setTenantId((int)$id);

            return $mail;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $user = $multiTenantUser
            ? new class ($userTenant) implements UserInterface, MultiTenantInterface {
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
            }
            : new class implements UserInterface {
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

        $voter = new MailAttachmentVoter(
            $em,
            new ParameterBag(['lle_hermes.tenant_class' => $multiTenant ? \stdClass::class : null]),
            $security,
        );

        return $voter->vote($token, $subject, [$attribute]);
    }
}
