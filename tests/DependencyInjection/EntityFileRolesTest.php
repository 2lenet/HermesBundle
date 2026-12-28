<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\DependencyInjection;

use Lle\HermesBundle\DependencyInjection\LleHermesExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Audit S4: the files attached to the templates were readable by anyone (PUBLIC_ACCESS), and the upload and the
 * delete of both configurations were open to every logged in user (the default role of entity-file-bundle).
 */
class EntityFileRolesTest extends TestCase
{
    public function testEachVerbOfEachConfigurationHasItsOwnRole(): void
    {
        $configurations = $this->prependedConfigurations();

        $this->assertSame([
            'role' => 'HERMES_TEMPLATE_ENTITYFILE_READ',
            'role_write' => 'HERMES_TEMPLATE_ENTITYFILE_WRITE',
            'role_delete' => 'HERMES_TEMPLATE_ENTITYFILE_DELETE',
        ], $this->roles($configurations['attached_file']));
        $this->assertSame([
            'role' => 'HERMES_MAIL_ENTITYFILE_READ',
            'role_write' => 'HERMES_MAIL_ENTITYFILE_WRITE',
            'role_delete' => 'HERMES_MAIL_ENTITYFILE_DELETE',
        ], $this->roles($configurations['mail_attached_file']));
    }

    /**
     * entity-file-bundle 1.4 removes the files of an entity removed with the ORM: a mail or a template does not
     * leave its attachments behind (the option can still be turned off in the project).
     */
    public function testTheFilesAreRemovedWithTheirMailAndTheirTemplate(): void
    {
        foreach ($this->prependedConfigurations() as $configuration) {
            $this->assertTrue($configuration['delete_with_entity']);
        }
    }

    public function testNoConfigurationIsPublic(): void
    {
        foreach ($this->prependedConfigurations() as $configuration) {
            foreach ($this->roles($configuration) as $role) {
                $this->assertNotSame('PUBLIC_ACCESS', $role);
            }
        }
    }

    /**
     * A `ROLE_` attribute given to a user as is would be granted by the role voter, without the tenant check.
     */
    public function testTheAttributesAreNotRolesThatCouldBeGivenAsIs(): void
    {
        foreach ($this->prependedConfigurations() as $configuration) {
            foreach ($this->roles($configuration) as $role) {
                $this->assertStringStartsNotWith('ROLE_', $role);
            }
        }
    }

    /**
     * @param array<string, mixed> $configuration
     *
     * @return array<string, mixed>
     */
    private function roles(array $configuration): array
    {
        return array_intersect_key($configuration, array_flip(['role', 'role_write', 'role_delete']));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function prependedConfigurations(): array
    {
        $container = new ContainerBuilder();
        (new LleHermesExtension())->prepend($container);

        return $container->getExtensionConfig('lle_entity_file')[0]['configurations'];
    }
}
