<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Crudit;

use Lle\CruditBundle\Crud\AbstractCrudConfig;
use Lle\CruditBundle\Security\DefaultRoleGenerator;
use Lle\HermesBundle\Crudit\Config\EmailErrorCrudConfig;
use Lle\HermesBundle\Crudit\Config\LinkCrudConfig;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Crudit\Config\PersonalizedTemplateCrudConfig;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Crudit\Config\TypeTemplateCrudConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Since Crudit 1.24 every brick of a tab has a role of its own, `ROLE_<CRUD>_<BRICK TYPE>_<TAB>`, and a tab is shown
 * when one of its bricks is granted. These roles are new: they are listed in UPGRADE-1.15.md, and a user has to be
 * given the ones of the tabs that it must keep seeing.
 */
class BrickRolesTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string[]}>
     */
    public static function configs(): iterable
    {
        yield 'mail' => [MailCrudConfig::class, [
            'ROLE_HERMES_MAIL_SUBLIST_RECIPIENTS',
            'ROLE_HERMES_MAIL_SUBLIST_CCRECIPIENTS',
            'ROLE_HERMES_MAIL_SUBLIST_LINKS',
            'ROLE_HERMES_MAIL_ENTITYFILE_ATTACHEDFILES',
        ]];
        yield 'link' => [LinkCrudConfig::class, ['ROLE_HERMES_LINK_SUBLIST_LINKOPENING']];
        yield 'email error' => [EmailErrorCrudConfig::class, ['ROLE_HERMES_EMAIL_ERROR_SUBLIST_ERRORS']];
        yield 'type of template' => [TypeTemplateCrudConfig::class, ['ROLE_HERMES_TYPETEMPLATE_SUBLIST_TEMPLATES']];
        yield 'template' => [TemplateCrudConfig::class, ['ROLE_HERMES_TEMPLATE_ENTITYFILE_ATTACHEDFILES']];
        yield 'personalized template' => [
            PersonalizedTemplateCrudConfig::class,
            ['ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_ATTACHEDFILES'],
        ];
    }

    /**
     * @param class-string $class
     * @param string[] $roles
     */
    #[DataProvider('configs')]
    public function testEveryBrickOfATabHasARoleOfItsOwn(string $class, array $roles): void
    {
        $config = $this->newConfig($class);
        $tabConfig = $config->getTabConfig();
        $this->assertNotNull($tabConfig);

        // what Crudit does when it builds the page
        DefaultRoleGenerator::applyToTabConfig((string)$config->getName(), $tabConfig);

        $found = [];
        foreach ($tabConfig->getTabs() as $tab) {
            foreach ($tab->getBricks() as $brick) {
                $found[] = $brick->getRole();
            }
        }

        $this->assertSame($roles, $found);
        $this->assertSame($found, array_values(array_unique($found)), 'two bricks share a role');
    }

    /**
     * @param class-string $class
     */
    private function newConfig(string $class): AbstractCrudConfig
    {
        $arguments = [];
        $constructor = (new \ReflectionClass($class))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($parameter->isDefaultValueAvailable()) {
                continue;
            }
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                /** @var class-string $name */
                $name = $type->getName();
                $arguments[] = $this->createStub($name);
            } else {
                $arguments[] = null;
            }
        }

        $config = new $class(...$arguments);
        $this->assertInstanceOf(AbstractCrudConfig::class, $config);

        return $config;
    }
}
