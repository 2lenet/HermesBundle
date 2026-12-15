<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Datasource;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Lle\CruditBundle\Datasource\AbstractDoctrineDatasource;
use Lle\CruditBundle\Datasource\DatasourceParams;
use Lle\CruditBundle\Filter\FilterState;
use Lle\HermesBundle\Contracts\TemplateInterface;
use Lle\HermesBundle\Crudit\Datasource\Filterset\TemplateFilterSet;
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
     * show, edit, delete... load the template here, not with buildQueryBuilder(): same restriction as the list.
     */
    public function get($id): ?object
    {
        $template = parent::get($id);
        if (!$template instanceof TemplateInterface || $template->getTenantId() === null) {
            return null;
        }

        return $this->multiTenantManager->isOwner($template) ? $template : null;
    }

    public function newInstance(): object
    {
        $template = parent::newInstance();
        if ($template instanceof TemplateInterface && $this->multiTenantManager->isMultiTenantEnabled()) {
            $template->setTenantId($this->multiTenantManager->getTenantId());
        }

        return $template;
    }

    public function buildQueryBuilder(?DatasourceParams $requestParams): QueryBuilder
    {
        $qb = parent::buildQueryBuilder($requestParams);

        $qb->andWhere('root.tenantId IS NOT NULL');
        if ($this->multiTenantManager->isMultiTenantEnabled()) {
            $qb->andWhere('root.tenantId = :id')
                ->setParameter('id', $this->multiTenantManager->getTenantId());
        }

        return $qb;
    }
}
