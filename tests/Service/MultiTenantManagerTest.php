<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Doctrine\ORM\QueryBuilder;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\User\UserInterface;

class MultiTenantManagerTest extends TestCase
{
    public function testAUserWithATenantOnlyOwnsWhatBelongsToIt(): void
    {
        $manager = $this->newManager(1);

        $this->assertTrue($manager->isOwner($this->newMail(1)));
        $this->assertFalse($manager->isOwner($this->newMail(2)));
        $this->assertFalse($manager->isOwner($this->newMail(null)));
        $this->assertTrue($manager->mustFilterByTenant());
    }

    public function testAnAdministratorOfAllTenantsOwnsEverything(): void
    {
        $manager = $this->newManager(null, \stdClass::class, true);

        $this->assertTrue($manager->isOwner($this->newMail(1)));
        $this->assertTrue($manager->isOwner($this->newMail(null)));
        $this->assertFalse($manager->mustFilterByTenant());
        $this->assertTrue($manager->canSeeAllTenants());
    }

    /**
     * A missing tenant alone (account badly created) is not enough: the role is needed too.
     */
    public function testAUserWithoutTenantAndWithoutTheRoleOnlyOwnsWhatHasNoTenant(): void
    {
        $manager = $this->newManager(null);

        $this->assertFalse($manager->isOwner($this->newMail(1)));
        $this->assertTrue($manager->isOwner($this->newMail(null)));
        $this->assertTrue($manager->mustFilterByTenant());
        $this->assertFalse($manager->canSeeAllTenants());
    }

    public function testTheRoleDoesNothingForAUserThatHasATenant(): void
    {
        $manager = $this->newManager(1, \stdClass::class, true);

        $this->assertFalse($manager->isOwner($this->newMail(2)));
        $this->assertTrue($manager->mustFilterByTenant());
        $this->assertFalse($manager->canSeeAllTenants());
    }

    public function testNothingIsFilteredWithoutTenantClass(): void
    {
        $manager = $this->newManager(1, null);

        $this->assertTrue($manager->isOwner($this->newMail(2)));
        $this->assertFalse($manager->mustFilterByTenant());
    }

    public function testTheListOfAUserWithATenantIsFilteredOnIt(): void
    {
        $qb = $this->createMock(QueryBuilder::class);
        $qb->expects($this->once())->method('andWhere')->with('root.tenantId = :tenantId')->willReturnSelf();
        $qb->expects($this->once())->method('setParameter')->with('tenantId', 1);

        $this->newManager(1)->filterByTenant($qb);
    }

    public function testTheListOfAUserWithoutTenantNorRoleOnlyHasWhatHasNoTenant(): void
    {
        $qb = $this->createMock(QueryBuilder::class);
        $qb->expects($this->once())->method('andWhere')->with('root.tenantId IS NULL');
        $qb->expects($this->never())->method('setParameter');

        $this->newManager(null)->filterByTenant($qb);
    }

    public function testTheListOfAnAdministratorOfAllTenantsIsNotFiltered(): void
    {
        $qb = $this->createMock(QueryBuilder::class);
        $qb->expects($this->never())->method('andWhere');

        $this->newManager(null, \stdClass::class, true)->filterByTenant($qb);
    }

    private function newMail(?int $tenantId): Mail
    {
        return (new Mail())->setTenantId($tenantId);
    }

    private function newManager(
        ?int $userTenant,
        ?string $tenantClass = \stdClass::class,
        bool $allTenants = false,
    ): MultiTenantManager {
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

        return new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => $tenantClass]), $security);
    }
}
