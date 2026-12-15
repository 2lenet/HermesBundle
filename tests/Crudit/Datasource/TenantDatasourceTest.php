<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Crudit\Datasource;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CruditBundle\Datasource\AbstractDoctrineDatasource;
use Lle\CruditBundle\Filter\FilterState;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Crudit\Datasource\MailDatasource;
use Lle\HermesBundle\Crudit\Datasource\PersonalizedTemplateDatasource;
use Lle\HermesBundle\Crudit\Datasource\RecipientDatasource;
use Lle\HermesBundle\Crudit\Datasource\TemplateDatasource;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Audit S3: Crudit loads the resource of show, edit and delete with get(), which ignores the tenant filter of
 * buildQueryBuilder().
 */
class TenantDatasourceTest extends TestCase
{
    private const int CURRENT_TENANT = 1;
    private const int OTHER_TENANT = 2;

    #[DataProvider('datasources')]
    public function testAResourceOfAnotherTenantIsNotFound(string $datasource, string $entity): void
    {
        $this->assertNull($this->newDatasource($datasource, $this->newResource($entity, self::OTHER_TENANT))->get(1));
    }

    #[DataProvider('datasources')]
    public function testAResourceOfTheTenantIsFound(string $datasource, string $entity): void
    {
        $resource = $this->newResource($entity, self::CURRENT_TENANT);

        $this->assertSame($resource, $this->newDatasource($datasource, $resource)->get(1));
    }

    #[DataProvider('datasources')]
    public function testEverythingIsFoundWithoutTenantClass(string $datasource, string $entity): void
    {
        $resource = $this->newResource($entity, self::OTHER_TENANT);

        $this->assertSame($resource, $this->newDatasource($datasource, $resource, null)->get(1));
    }

    public function testAnUnknownResourceIsStillNull(): void
    {
        $this->assertNull($this->newDatasource(MailDatasource::class, null)->get(1));
    }

    public function testAGlobalTemplateIsNotAPersonalizedTemplate(): void
    {
        $template = $this->newResource(Template::class, null);

        $this->assertNull($this->newDatasource(PersonalizedTemplateDatasource::class, $template)->get(1));
    }

    public function testTheGlobalTemplateScreenDoesNotReachTheTemplateOfATenant(): void
    {
        $datasource = $this->newTemplateDatasource($this->newResource(Template::class, self::OTHER_TENANT));

        $this->assertNull($datasource->get(1));
    }

    public function testTheGlobalTemplateScreenStillReachesAGlobalTemplate(): void
    {
        $template = $this->newResource(Template::class, null);

        $this->assertSame($template, $this->newTemplateDatasource($template)->get(1));
    }

    public function testANewPersonalizedTemplateHasTheTenantOfTheUser(): void
    {
        $datasource = $this->newDatasource(PersonalizedTemplateDatasource::class, null);

        $this->assertSame(self::CURRENT_TENANT, $this->tenantOfANewTemplate($datasource));
    }

    /**
     * A user without tenant that has the role ALL_TENANTS is an administrator of the whole application: it reaches the
     * resources of every tenant.
     */
    #[DataProvider('datasources')]
    public function testAnAdministratorOfAllTenantsFindsTheResourceOfAnyTenant(string $datasource, string $entity): void
    {
        $resource = $this->newResource($entity, self::OTHER_TENANT);

        $this->assertSame(
            $resource,
            $this->newDatasource($datasource, $resource, \stdClass::class, null, true)->get(1),
        );
    }

    /**
     * A missing tenant alone opens nothing.
     */
    #[DataProvider('datasources')]
    public function testAUserWithoutTenantAndWithoutTheRoleDoesNotFindTheResourceOfATenant(
        string $datasource,
        string $entity,
    ): void {
        $resource = $this->newResource($entity, self::OTHER_TENANT);

        $this->assertNull($this->newDatasource($datasource, $resource, \stdClass::class, null)->get(1));
    }

    public function testAUserWithoutTenantStillDoesNotTakeAGlobalTemplateForAPersonalizedOne(): void
    {
        $template = $this->newResource(Template::class, null);

        $this->assertNull(
            $this->newDatasource(
                PersonalizedTemplateDatasource::class,
                $template,
                \stdClass::class,
                null,
                true,
            )->get(1),
        );
    }

    public function testANewPersonalizedTemplateOfAUserWithoutTenantHasNoneYet(): void
    {
        $datasource = $this->newDatasource(PersonalizedTemplateDatasource::class, null, \stdClass::class, null);

        $this->assertNull($this->tenantOfANewTemplate($datasource));
    }

    public function testANewPersonalizedTemplateHasNoTenantWithoutTenantClass(): void
    {
        $datasource = $this->newDatasource(PersonalizedTemplateDatasource::class, null, null);

        $this->assertNull($this->tenantOfANewTemplate($datasource));
    }

    private function newTemplateDatasource(?object $resource): TemplateDatasource
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($resource);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new TemplateDatasource($em, $this->createStub(FilterState::class), Template::class);
    }

    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function datasources(): iterable
    {
        yield 'mail' => [MailDatasource::class, Mail::class];
        yield 'recipient' => [RecipientDatasource::class, Recipient::class];
        yield 'personalized template' => [PersonalizedTemplateDatasource::class, Template::class];
    }

    private function newResource(string $entity, ?int $tenantId): MultiTenantInterface
    {
        /** @var Mail|Recipient|Template $resource */
        $resource = new $entity();
        $resource->setTenantId($tenantId);

        return $resource;
    }

    private function newDatasource(
        string $datasource,
        ?object $resource,
        ?string $tenantClass = \stdClass::class,
        ?int $userTenant = self::CURRENT_TENANT,
        bool $allTenants = false,
    ): MailDatasource|RecipientDatasource|PersonalizedTemplateDatasource {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($resource);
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
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $role): bool => $allTenants && $role === MultiTenantManager::ALL_TENANTS_ROLE,
        );
        $manager = new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => $tenantClass]), $security);

        if ($datasource === PersonalizedTemplateDatasource::class) {
            return new PersonalizedTemplateDatasource(
                $em,
                $this->createStub(FilterState::class),
                $manager,
                Template::class,
            );
        }

        /** @var MailDatasource|RecipientDatasource $created */
        $created = new $datasource($em, $this->createStub(FilterState::class), $manager);

        return $created;
    }

    private function tenantOfANewTemplate(AbstractDoctrineDatasource $datasource): ?int
    {
        $template = $datasource->newInstance();
        $this->assertInstanceOf(Template::class, $template);

        return $template->getTenantId();
    }
}
