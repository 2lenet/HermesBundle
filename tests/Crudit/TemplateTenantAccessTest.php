<?php

declare(strict_types=1);

namespace App\Tests\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CruditBundle\Filter\FilterState;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Crudit\Datasource\PersonalizedTemplateDatasource;
use Lle\HermesBundle\Crudit\Datasource\TemplateDatasource;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * show, edit, delete and editdata load the template with get(): it must return nothing that the list hides.
 */
class TemplateTenantAccessTest extends TestCase
{
    private const int TENANT_ID = 1;
    private const int OTHER_TENANT_ID = 2;

    /**
     * @return iterable<string, array{int|null, bool}>
     */
    public static function sharedProvider(): iterable
    {
        yield 'shared template' => [null, true];
        yield 'template of a tenant' => [self::OTHER_TENANT_ID, false];
    }

    #[DataProvider('sharedProvider')]
    public function testTheTemplateCrudOnlyGivesSharedTemplates(?int $templateTenantId, bool $expected): void
    {
        $datasource = new TemplateDatasource(
            $this->newEntityManager($templateTenantId),
            $this->createStub(FilterState::class),
            Template::class,
        );

        self::assertSame($expected, $datasource->get(1) !== null);
    }

    /**
     * @return iterable<string, array{int|null, int|null, bool}>
     */
    public static function personalizedProvider(): iterable
    {
        yield 'own template' => [self::TENANT_ID, self::TENANT_ID, true];
        yield 'template of another tenant' => [self::OTHER_TENANT_ID, self::TENANT_ID, false];
        yield 'shared template' => [null, self::TENANT_ID, false];
        yield 'user without tenant' => [self::TENANT_ID, null, false];
        yield 'shared template, user without tenant' => [null, null, false];
    }

    #[DataProvider('personalizedProvider')]
    public function testThePersonalizedCrudOnlyGivesTheTemplatesOfTheTenant(
        ?int $templateTenantId,
        ?int $userTenantId,
        bool $expected,
    ): void {
        $datasource = $this->newPersonalizedDatasource($templateTenantId, $userTenantId);

        self::assertSame($expected, $datasource->get(1) !== null);
    }

    public function testANewPersonalizedTemplateBelongsToTheTenantOfTheUser(): void
    {
        $template = $this->newPersonalizedDatasource(null, self::TENANT_ID)->newInstance();

        self::assertInstanceOf(Template::class, $template);
        self::assertSame(self::TENANT_ID, $template->getTenantId());
    }

    private function newPersonalizedDatasource(
        ?int $templateTenantId,
        ?int $userTenantId,
    ): PersonalizedTemplateDatasource {
        $user = $this->createStubForIntersectionOfInterfaces([UserInterface::class, MultiTenantInterface::class]);
        $user->method('getTenantId')->willReturn($userTenantId);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new PersonalizedTemplateDatasource(
            $this->newEntityManager($templateTenantId),
            $this->createStub(FilterState::class),
            new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => 'App\Entity\Company']), $security),
            Template::class,
        );
    }

    private function newEntityManager(?int $templateTenantId): EntityManagerInterface
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn((new Template())->setTenantId($templateTenantId));
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return $entityManager;
    }
}
