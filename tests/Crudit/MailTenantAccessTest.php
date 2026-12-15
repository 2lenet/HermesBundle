<?php

declare(strict_types=1);

namespace App\Tests\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CruditBundle\Filter\FilterState;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Crudit\Datasource\MailDatasource;
use Lle\HermesBundle\Crudit\Datasource\RecipientDatasource;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * edit, delete and editdata load the mail or the recipient with get(): nothing of another tenant.
 */
class MailTenantAccessTest extends TestCase
{
    private const int TENANT_ID = 1;
    private const int OTHER_TENANT_ID = 2;
    private const string TENANT_CLASS = 'App\Entity\Company';

    /**
     * @return iterable<string, array{int, string|null, bool}>
     */
    public static function tenantProvider(): iterable
    {
        yield 'own tenant' => [self::TENANT_ID, self::TENANT_CLASS, true];
        yield 'another tenant' => [self::OTHER_TENANT_ID, self::TENANT_CLASS, false];
        yield 'multitenant disabled' => [self::OTHER_TENANT_ID, null, true];
    }

    #[DataProvider('tenantProvider')]
    public function testTheMailCrudOnlyGivesTheMailsOfTheTenant(int $tenantId, ?string $class, bool $expected): void
    {
        $mail = new Mail();
        $mail->setTenantId($tenantId);
        $datasource = new MailDatasource(
            $this->newEntityManager($mail),
            $this->createStub(FilterState::class),
            $this->newMultiTenantManager($class),
        );

        self::assertSame($expected ? $mail : null, $datasource->get(1));
    }

    #[DataProvider('tenantProvider')]
    public function testTheRecipientCrudOnlyGivesTheRecipientsOfTheTenant(
        int $tenantId,
        ?string $class,
        bool $expected,
    ): void {
        $recipient = new Recipient();
        $recipient->setTenantId($tenantId);
        $datasource = new RecipientDatasource(
            $this->newEntityManager($recipient),
            $this->createStub(FilterState::class),
            $this->newMultiTenantManager($class),
        );

        self::assertSame($expected ? $recipient : null, $datasource->get(1));
    }

    private function newMultiTenantManager(?string $tenantClass): MultiTenantManager
    {
        $user = $this->createStubForIntersectionOfInterfaces([UserInterface::class, MultiTenantInterface::class]);
        $user->method('getTenantId')->willReturn(self::TENANT_ID);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => $tenantClass]), $security);
    }

    private function newEntityManager(object $entity): EntityManagerInterface
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($entity);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return $entityManager;
    }
}
