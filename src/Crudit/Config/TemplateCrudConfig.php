<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Config;

use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Dto\Action\EditAction;
use Lle\CruditBundle\Dto\Action\ItemAction;
use Lle\CruditBundle\Dto\Field\Field;
use Lle\CruditBundle\Dto\Icon;
use Lle\CruditBundle\Dto\Path;
use Lle\EntityFileBundle\Crudit\Brick\EntityFileBrickConfig;
use Lle\HermesBundle\Crudit\Datasource\TemplateDatasource;
use Lle\HermesBundle\Entity\Template;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class TemplateCrudConfig extends AbstractCrudConfig
{
    public const ACTION_DUPLICATE = 'duplicate';
    public const ACTION_COPY_FOR_TENANT = 'copy_for_tenant';
    public const ATTACHED_FILE_CONFIG = 'attached_file';

    public function __construct(
        TemplateDatasource $datasource,
        protected ParameterBagInterface $parameterBag,
    ) {
        $this->datasource = $datasource;
    }

    public function getName(): string
    {
        return 'HERMES_TEMPLATE';
    }

    /**
     * @param string $key
     * @return Field[]
     */
    public function getFields($key): array
    {
        $libelle = Field::new('libelle');
        $subject = Field::new('subject');
        $senderName = Field::new('senderName');
        $senderEmail = Field::new('senderEmail');
        $code = Field::new('code');
        $html = Field::new('html')
            ->setTemplate('@LleHermes/crud/_template_html.html.twig')
            ->setCssClass('col-12');
        $unsubscriptions = Field::new('unsubscriptions');
        $statistics = Field::new('statistics');
        $customBounceEmail = Field::new('customBounceEmail');
        $typeTemplate = Field::new('typeTemplate');

        if ($key == CrudConfigInterface::INDEX) {
            return [
                $libelle,
                $subject,
                $senderName,
                $senderEmail,
                $code,
                $unsubscriptions,
                $typeTemplate,
                $statistics,
            ];
        }

        return [
            $libelle,
            $subject,
            $senderName,
            $senderEmail,
            $code,
            $html,
            $unsubscriptions,
            $typeTemplate,
            $statistics,
            $customBounceEmail,
        ];
    }

    public function getListActions(): array
    {
        $actions = parent::getListActions();
        $actions[CrudConfigInterface::ACTION_ADD]
            ->setModal('@LleHermes/crud/template/add_modal.html.twig')
            ->setConfig([
                'types' => [Template::TYPE_HTML, Template::TYPE_CKEDITOR, Template::TYPE_MJML],
            ]);

        return $actions;
    }

    public function getItemActions(): array
    {
        $actions = parent::getItemActions();

        $actions[self::ACTION_DUPLICATE] = ItemAction::new(
            'crud.action.duplicate',
            Path::new('lle_hermes_template_duplicate'),
            Icon::new('clone')
        )
            ->setRole('ROLE_HERMES_TEMPLATE_DUPLICATE')
            ->setMethod('POST')
            ->setDropdown(true);

        if ($this->parameterBag->get('lle_hermes.tenant_class')) {
            $actions[self::ACTION_COPY_FOR_TENANT] = ItemAction::new(
                'crud.action.copy_for_tenant',
                Path::new('lle_hermes_crudit_template_copyfortenant'),
                Icon::new('share')
            )
                ->setRole('ROLE_HERMES_TEMPLATE_COPYFORTENANT')
                ->setMethod('POST')
                ->setDropdown(true);
        }

        return $actions;
    }

    public function getTabs(): array
    {
        return [
            "tab.attached_files" => EntityFileBrickConfig::new(self::ATTACHED_FILE_CONFIG),
        ];
    }

    public function getRootRoute(): string
    {
        return 'lle_hermes_crudit_template';
    }
}
