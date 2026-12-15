<?php

declare(strict_types=1);

namespace App\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\DependencyInjection\LleHermesExtension;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Security\MailAttachmentVoter;
use Lle\HermesBundle\Security\TemplateAttachmentVoter;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The attached files follow the rights of their template or mail, and its tenant.
 */
class AttachmentVoterTest extends TestCase
{
    private const int TENANT_ID = 1;
    private const int OTHER_TENANT_ID = 2;
    private const string TEMPLATE_SHOW = 'ROLE_HERMES_TEMPLATE_SHOW';
    private const string TEMPLATE_EDIT = 'ROLE_HERMES_TEMPLATE_EDIT';
    private const string PERSONALIZED_SHOW = 'ROLE_HERMES_PERSONALIZED_TEMPLATE_SHOW';
    private const string PERSONALIZED_EDIT = 'ROLE_HERMES_PERSONALIZED_TEMPLATE_EDIT';
    private const string MAIL_SHOW = 'ROLE_HERMES_MAIL_SHOW';
    private const string MAIL_EDIT = 'ROLE_HERMES_MAIL_EDIT';

    public function testEveryAttachmentConfigurationUsesTheVoters(): void
    {
        $container = new ContainerBuilder();
        (new LleHermesExtension())->prepend($container);

        $configurations = $container->getExtensionConfig('lle_entity_file')[0]['configurations'];

        self::assertSame(
            [TemplateAttachmentVoter::READ, TemplateAttachmentVoter::WRITE, TemplateAttachmentVoter::DELETE],
            $this->rolesOf($configurations['attached_file']),
        );
        self::assertSame(
            [MailAttachmentVoter::READ, MailAttachmentVoter::WRITE, MailAttachmentVoter::DELETE],
            $this->rolesOf($configurations['mail_attached_file']),
        );
    }

    /**
     * @return iterable<string, array{int|null, string, string, bool}>
     */
    public static function templateProvider(): iterable
    {
        $read = TemplateAttachmentVoter::READ;
        $write = TemplateAttachmentVoter::WRITE;
        $delete = TemplateAttachmentVoter::DELETE;

        yield 'shared, read' => [null, $read, self::TEMPLATE_SHOW, true];
        yield 'shared, write' => [null, $write, self::TEMPLATE_EDIT, true];
        yield 'shared, delete' => [null, $delete, self::TEMPLATE_EDIT, true];
        yield 'shared, write with the show role only' => [null, $write, self::TEMPLATE_SHOW, false];
        yield 'shared, delete with the show role only' => [null, $delete, self::TEMPLATE_SHOW, false];
        yield 'shared, write with the personalized role' => [null, $write, self::PERSONALIZED_EDIT, false];
        yield 'own, read' => [self::TENANT_ID, $read, self::PERSONALIZED_SHOW, true];
        yield 'own, write' => [self::TENANT_ID, $write, self::PERSONALIZED_EDIT, true];
        yield 'own, delete' => [self::TENANT_ID, $delete, self::PERSONALIZED_EDIT, true];
        yield 'own, write with the role of shared templates' => [self::TENANT_ID, $write, self::TEMPLATE_EDIT, false];
        yield 'other tenant, read' => [self::OTHER_TENANT_ID, $read, self::PERSONALIZED_SHOW, false];
        yield 'other tenant, write' => [self::OTHER_TENANT_ID, $write, self::PERSONALIZED_EDIT, false];
        yield 'other tenant, delete' => [self::OTHER_TENANT_ID, $delete, self::PERSONALIZED_EDIT, false];
    }

    #[DataProvider('templateProvider')]
    public function testTheFilesOfATemplate(?int $tenantId, string $attribute, string $role, bool $expected): void
    {
        $template = (new Template())->setTenantId($tenantId);
        $security = $this->newSecurity($role);
        $voter = new TemplateAttachmentVoter(
            $this->newEntityManager($template),
            $security,
            $this->newMultiTenantManager($security),
            Template::class,
        );

        $this->assertVote($expected, $voter, $attribute, $template, TemplateAttachmentVoter::WRITE);
    }

    /**
     * @return iterable<string, array{int, string, string, bool}>
     */
    public static function mailProvider(): iterable
    {
        $read = MailAttachmentVoter::READ;
        $write = MailAttachmentVoter::WRITE;
        $delete = MailAttachmentVoter::DELETE;

        yield 'own, read' => [self::TENANT_ID, $read, self::MAIL_SHOW, true];
        yield 'own, write' => [self::TENANT_ID, $write, self::MAIL_EDIT, true];
        yield 'own, delete' => [self::TENANT_ID, $delete, self::MAIL_EDIT, true];
        yield 'own, delete with the show role only' => [self::TENANT_ID, $delete, self::MAIL_SHOW, false];
        yield 'other tenant, read' => [self::OTHER_TENANT_ID, $read, self::MAIL_SHOW, false];
        yield 'other tenant, write' => [self::OTHER_TENANT_ID, $write, self::MAIL_EDIT, false];
        yield 'other tenant, delete' => [self::OTHER_TENANT_ID, $delete, self::MAIL_EDIT, false];
    }

    #[DataProvider('mailProvider')]
    public function testTheFilesOfAMail(int $tenantId, string $attribute, string $role, bool $expected): void
    {
        $mail = new Mail();
        $mail->setTenantId($tenantId);
        $security = $this->newSecurity($role);
        $voter = new MailAttachmentVoter(
            $this->newEntityManager($mail),
            $security,
            $this->newMultiTenantManager($security),
        );

        $this->assertVote($expected, $voter, $attribute, $mail, MailAttachmentVoter::WRITE);
    }

    public function testTheFileOfADeletedTemplateIsRefused(): void
    {
        $security = $this->newSecurity(self::TEMPLATE_SHOW);
        $voter = new TemplateAttachmentVoter(
            $this->newEntityManager(null),
            $security,
            $this->newMultiTenantManager($security),
            Template::class,
        );

        $this->assertVote(false, $voter, TemplateAttachmentVoter::READ, new Template(), TemplateAttachmentVoter::WRITE);
    }

    /**
     * entity-file-bundle gives the owner of the file to add one, the file itself to read or delete it.
     */
    private function assertVote(
        bool $expected,
        VoterInterface $voter,
        string $attribute,
        object $owner,
        string $writeAttribute,
    ): void {
        $subject = $attribute === $writeAttribute ? $owner : (new EntityFile())->setEntityId(1);

        self::assertSame(
            $expected ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $voter->vote(new NullToken(), $subject, [$attribute]),
        );
    }

    /**
     * @param array<string, string> $configuration
     *
     * @return array<int, string|null>
     */
    private function rolesOf(array $configuration): array
    {
        return [
            $configuration['role'] ?? null,
            $configuration['role_write'] ?? null,
            $configuration['role_delete'] ?? null,
        ];
    }

    private function newSecurity(string $grantedRole): Security
    {
        $user = $this->createStubForIntersectionOfInterfaces([UserInterface::class, MultiTenantInterface::class]);
        $user->method('getTenantId')->willReturn(self::TENANT_ID);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(static fn(string $role) => $role === $grantedRole);

        return $security;
    }

    private function newMultiTenantManager(Security $security): MultiTenantManager
    {
        return new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => 'App\Entity\Company']), $security);
    }

    private function newEntityManager(?object $entity): EntityManagerInterface
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($entity);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return $entityManager;
    }
}
