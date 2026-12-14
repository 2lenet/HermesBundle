<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Security\MailAttachmentVoter;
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

    public function testAFileWhoseMailIsGoneIsRefusedWithATenant(): void
    {
        $file = (new EntityFile())->setEntityId(99);

        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(MailAttachmentVoter::READ, $file, ['ROLE_HERMES_MAIL_ENTITYFILE_READ'], true, null),
        );
    }

    private function newSubject(string $attribute, int $tenantId): object
    {
        $mail = new Mail();
        $mail->setTenantId($tenantId);

        // reading and deleting are asked with the file, writing with the mail
        return $attribute === MailAttachmentVoter::WRITE ? $mail : (new EntityFile())->setEntityId($tenantId);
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
    ): int {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => in_array($role, $roles, true),
        );

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(function (mixed $id) use ($mailOfTheFile, $subject): ?Mail {
            if ($mailOfTheFile !== null || $id === 99) {
                return $mailOfTheFile;
            }
            $mail = new Mail();
            $mail->setTenantId((int)$id);

            return $mail;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $user = new class (self::TENANT) implements UserInterface, MultiTenantInterface {
            public function __construct(private readonly int $tenantId)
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

        $voter = new MailAttachmentVoter(
            $em,
            new ParameterBag(['lle_hermes.tenant_class' => $multiTenant ? \stdClass::class : null]),
            $security,
        );

        return $voter->vote($token, $subject, [$attribute]);
    }
}
