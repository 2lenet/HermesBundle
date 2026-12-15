<?php

namespace Lle\HermesBundle\Service;

use Doctrine\ORM\QueryBuilder;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class MultiTenantManager
{
    /**
     * Given to the administrators of the whole application. A user reaches every tenant only if it has no tenant
     * AND this role: a missing tenant alone (account badly created, tenant not attached yet) opens nothing.
     */
    public const string ALL_TENANTS_ROLE = 'ROLE_HERMES_ALL_TENANTS';

    public function __construct(
        private readonly ParameterBagInterface $parameters,
        private readonly Security $security
    ) {
    }

    public function isMultiTenantEnabled(): bool
    {
        if ($this->parameters->get('lle_hermes.tenant_class')) {
            return true;
        }

        return false;
    }

    public function getTenantId(): ?int
    {
        /** @var ?MultiTenantInterface $user */
        /** @phpstan-ignore-next-line */
        $user = $this->security->getUser();

        return $user?->getTenantId();
    }

    public function getTenantClass(): ?string
    {
        /** @var ?class-string $class */
        $class = $this->parameters->get('lle_hermes.tenant_class');

        return $class;
    }

    /**
     * Administrator of the whole application: no tenant, and the role ALL_TENANTS_ROLE. Both are needed.
     */
    public function canSeeAllTenants(): bool
    {
        return $this->isMultiTenantEnabled()
            && $this->getTenantId() === null
            && $this->security->isGranted(self::ALL_TENANTS_ROLE);
    }

    /**
     * An administrator of the whole application (canSeeAllTenants()) reaches everything; the others only what belongs
     * to their tenant (a user without tenant, nor the role, only reaches what has none).
     */
    public function isOwner(MultiTenantInterface $object): bool
    {
        if (!$this->isMultiTenantEnabled() || $this->canSeeAllTenants()) {
            return true;
        }

        return $object->getTenantId() === $this->getTenantId();
    }

    /**
     * Restricts a list to what the user reaches: its tenant, or what has none for a user without tenant (nor the role).
     * Nothing is added for an administrator of the whole application.
     */
    public function filterByTenant(QueryBuilder $qb, string $alias = 'root'): void
    {
        if (!$this->mustFilterByTenant()) {
            return;
        }

        $tenantId = $this->getTenantId();
        if ($tenantId === null) {
            $qb->andWhere($alias . '.tenantId IS NULL');

            return;
        }

        $qb->andWhere($alias . '.tenantId = :tenantId')->setParameter('tenantId', $tenantId);
    }

    /**
     * Whether the lists have to be restricted to the tenant of the user: multi-tenant, and not an administrator of
     * the whole application.
     */
    public function mustFilterByTenant(): bool
    {
        return $this->isMultiTenantEnabled() && !$this->canSeeAllTenants();
    }
}
