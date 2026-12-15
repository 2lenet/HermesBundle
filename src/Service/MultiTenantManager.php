<?php

namespace Lle\HermesBundle\Service;

use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class MultiTenantManager
{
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
     * A user without tenant (an administrator of the whole application) reaches everything; a user that has one only
     * reaches what belongs to its tenant.
     */
    public function isOwner(MultiTenantInterface $object): bool
    {
        if ($this->isMultiTenantEnabled()) {
            $tenantId = $this->getTenantId();
            if ($tenantId !== null && $object->getTenantId() !== $tenantId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the lists have to be restricted to a tenant: multi-tenant, and a user that belongs to one.
     */
    public function mustFilterByTenant(): bool
    {
        return $this->isMultiTenantEnabled() && $this->getTenantId() !== null;
    }
}
