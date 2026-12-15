<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Datasource;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Lle\CruditBundle\Datasource\AbstractDoctrineDatasource;
use Lle\CruditBundle\Datasource\DatasourceParams;
use Lle\CruditBundle\Filter\FilterState;
use Lle\HermesBundle\Crudit\Datasource\Filterset\TemplateFilterSet;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Contracts\TemplateInterface;
use Lle\HermesBundle\Service\MultiTenantManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\Attribute\Required;

class PersonalizedTemplateDatasource extends AbstractDoctrineDatasource
{
    public function __construct(
        EntityManagerInterface $entityManager,
        FilterState $filterState,
        private readonly MultiTenantManager $multiTenantManager,
        #[Autowire(param: 'lle_hermes.template_class')]
        private string $templateClass,
    ) {
        parent::__construct($entityManager, $filterState);
    }

    public function getClassName(): string
    {
        return $this->templateClass;
    }

    #[Required]
    public function setFilterset(TemplateFilterSet $filterSet): void
    {
        $this->filterset = $filterSet;
    }

    /**
     * The tenant filter of buildQueryBuilder() is not applied by get(), which every show, edit and delete of Crudit
     * goes through: a resource of another tenant is answered as a resource that does not exist.
     */
    public function get($id): ?object
    {
        $resource = parent::get($id);
        if ($resource instanceof MultiTenantInterface && !$this->multiTenantManager->isOwner($resource)) {
            return null;
        }

        if ($resource instanceof MultiTenantInterface && $resource->getTenantId() === null) {
            return null;
        }

        return $resource;
    }

    /**
     * The tenant of a new personalized template is the one of the user, never a value sent by the form (a hidden
     * field could be changed to create a template for another tenant). A user without tenant has none to give: the
     * form (PersonalizedTemplateType) makes it choose one. It is not touched when a template is edited.
     */
    public function newInstance(): object
    {
        $template = parent::newInstance();
        if (
            $template instanceof TemplateInterface
            && $this->multiTenantManager->isMultiTenantEnabled()
            && $this->multiTenantManager->getTenantId() !== null
        ) {
            $template->setTenantId($this->multiTenantManager->getTenantId());
        }

        return $template;
    }

    public function buildQueryBuilder(?DatasourceParams $requestParams): QueryBuilder
    {
        $qb = parent::buildQueryBuilder($requestParams);

        $qb->andWhere('root.tenantId IS NOT NULL');
        if ($this->multiTenantManager->mustFilterByTenant()) {
            $qb->andWhere('root.tenantId = :id')
                ->setParameter('id', $this->multiTenantManager->getTenantId());
        }

        return $qb;
    }
}
