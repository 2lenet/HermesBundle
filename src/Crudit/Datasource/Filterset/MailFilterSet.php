<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Datasource\Filterset;

use Lle\CruditBundle\Datasource\AbstractFilterSet;
use Lle\CruditBundle\Filter\FilterType\ChoiceFilterType;
use Lle\CruditBundle\Filter\FilterType\EntityFilterType;
use Lle\CruditBundle\Filter\FilterType\PeriodeFilterType;
use Lle\CruditBundle\Filter\FilterType\StringFilterType;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\TypeTemplate;

class MailFilterSet extends AbstractFilterSet
{
    public function getFilters(): array
    {
        return [
            StringFilterType::new('subject'),
            PeriodeFilterType::new('sendingDate'),
            ChoiceFilterType::new('status', [
                'status.draft' => Mail::STATUS_DRAFT,
                'status.sending' => Mail::STATUS_SENDING,
                'status.sent' => Mail::STATUS_SENT,
                'status.sent_with_errors' => Mail::STATUS_SENT_WITH_ERRORS,
                'status.cancelled' => Mail::STATUS_CANCELLED,
                'status.error' => Mail::STATUS_ERROR,
            ]),
            StringFilterType::new('recipients:toEmail')
                ->setLabel('field.toemail'),
            EntityFilterType::new(
                'template:typeTemplate',
                TypeTemplate::class,
                'lle_hermes_crudit_typetemplate_autocomplete',
            )
                ->setLabel('field.typetemplate'),
        ];
    }
}
