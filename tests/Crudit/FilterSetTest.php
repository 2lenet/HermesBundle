<?php

namespace App\Tests\Crudit;

use Lle\CruditBundle\Datasource\AbstractFilterSet;
use Lle\CruditBundle\Filter\FilterType\EntityFilterType;
use Lle\HermesBundle\Crudit\Datasource\Filterset\MailFilterSet;
use Lle\HermesBundle\Crudit\Datasource\Filterset\TemplateFilterSet;
use Lle\HermesBundle\Entity\TypeTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilterSetTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractFilterSet, string}>
     */
    public static function typeTemplateFilterProvider(): iterable
    {
        yield 'templates' => [new TemplateFilterSet(), 'typeTemplate'];
        yield 'mails' => [new MailFilterSet(), 'template:typeTemplate'];
    }

    #[DataProvider('typeTemplateFilterProvider')]
    public function testTheListCanBeFilteredByTemplateType(AbstractFilterSet $filterSet, string $id): void
    {
        $filters = array_values(array_filter(
            $filterSet->getFilters(),
            fn($filter) => $filter->getId() === $id,
        ));

        self::assertCount(1, $filters);
        $filter = $filters[0];
        self::assertInstanceOf(EntityFilterType::class, $filter);
        self::assertSame(TypeTemplate::class, $filter->getEntityClass());
        self::assertSame('lle_hermes_crudit_typetemplate_autocomplete', $filter->getDataRoute());
        self::assertSame('field.typetemplate', $filter->getLabel());
    }
}
