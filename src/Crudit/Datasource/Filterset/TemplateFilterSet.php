<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Datasource\Filterset;

use Lle\CruditBundle\Datasource\AbstractFilterSet;
use Lle\CruditBundle\Filter\FilterType\EntityFilterType;
use Lle\CruditBundle\Filter\FilterType\StringFilterType;
use Lle\HermesBundle\Entity\TypeTemplate;

class TemplateFilterSet extends AbstractFilterSet
{
    public function getFilters(): array
    {
        return [
            StringFilterType::new('libelle'),
            StringFilterType::new('subject'),
            StringFilterType::new('senderName'),
            StringFilterType::new('senderEmail'),
            StringFilterType::new('code'),
            StringFilterType::new('unsubscriptions'),
            EntityFilterType::new('typeTemplate', TypeTemplate::class, 'lle_hermes_crudit_typetemplate_autocomplete'),
        ];
    }
}
