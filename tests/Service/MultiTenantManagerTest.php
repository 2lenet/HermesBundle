<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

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

    public function testAUserWithoutTenantOwnsEverything(): void
    {
        $manager = $this->newManager(null);

        $this->assertTrue($manager->isOwner($this->newMail(1)));
        $this->assertTrue($manager->isOwner($this->newMail(null)));
        $this->assertFalse($manager->mustFilterByTenant());
    }

    public function testNothingIsFilteredWithoutTenantClass(): void
    {
        $manager = $this->newManager(1, null);

        $this->assertTrue($manager->isOwner($this->newMail(2)));
        $this->assertFalse($manager->mustFilterByTenant());
    }

    private function newMail(?int $tenantId): Mail
    {
        return (new Mail())->setTenantId($tenantId);
    }

    private function newManager(?int $userTenant, ?string $tenantClass = \stdClass::class): MultiTenantManager
    {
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

        return new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => $tenantClass]), $security);
    }
}
