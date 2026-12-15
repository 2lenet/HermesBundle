<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Form;

use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Form\PersonalizedTemplateType;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A personalized template always belongs to a tenant: a user that has one gives it (nothing to ask), a user that has
 * none, an administrator, has to choose it, for a new template only.
 */
class PersonalizedTemplateTenantChoiceTest extends TestCase
{
    public function testAnAdministratorWithoutTenantChoosesTheTenantOfANewTemplate(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())->method('add')->with('tenant');
        $builder->expects($this->once())->method('addEventListener');

        $this->addTenantChoice($builder, new Template(), null, \stdClass::class);
    }

    public function testTheRouteOfTheAutocompleteIsTheOneOfTheConfiguration(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())->method('add')->with(
            'tenant',
            $this->anything(),
            $this->callback(static fn (array $options): bool => $options['route'] === 'app_tenants'),
        );

        $this->addTenantChoice($builder, new Template(), null, \stdClass::class, 'app_tenants');
    }

    public function testAUserWithATenantIsNotAskedAnything(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->never())->method('add');

        $this->addTenantChoice($builder, new Template(), 1, \stdClass::class);
    }

    public function testTheTenantOfATemplateThatExistsIsNotChanged(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->never())->method('add');

        $this->addTenantChoice($builder, (new Template())->setTenantId(3), null, \stdClass::class);
    }

    public function testNothingIsAskedWithoutTenantClass(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->never())->method('add');

        $this->addTenantChoice($builder, new Template(), null, null);
    }

    private function addTenantChoice(
        FormBuilderInterface $builder,
        Template $template,
        ?int $userTenant,
        ?string $tenantClass,
        ?string $route = null,
    ): void {
        $manager = $this->createStub(MultiTenantManager::class);
        $manager->method('getTenantId')->willReturn($userTenant);
        $manager->method('canSeeAllTenants')->willReturn($userTenant === null && $tenantClass !== null);
        $manager->method('getTenantClass')->willReturn($tenantClass);

        $type = new PersonalizedTemplateType($manager, false, Template::class, $route);
        (new \ReflectionMethod($type, 'addTenantChoice'))->invoke($type, $builder, $template);
    }
}
