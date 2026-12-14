<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Crudit\Config;

use Lle\CruditBundle\Contracts\CrudConfigInterface;
use Lle\CruditBundle\Dto\Action\ItemAction;
use Lle\CruditBundle\Dto\Action\ListAction;
use Lle\CruditBundle\Dto\Field\Field;
use Lle\CruditBundle\Dto\Icon;
use Lle\CruditBundle\Dto\Path;
use Lle\CruditBundle\Field\DoctrineEntityField;
use Lle\HermesBundle\Crudit\Datasource\RecipientDatasource;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Form\Type\BatchResendType;

class RecipientCrudConfig extends AbstractCrudConfig
{
    public function __construct(
        RecipientDatasource $datasource,
    ) {
        $this->datasource = $datasource;
    }

    public function getName(): string
    {
        return 'HERMES_RECIPIENT';
    }

    /**
     * @param string $key
     * @return Field[]
     */
    public function getFields($key): array
    {
        $mail = Field::new('mail', DoctrineEntityField::class, [
            'route' => 'lle_hermes_crudit_mail_show',
            'routeRole' => 'ROLE_HERMES_MAIL_SHOW',
        ]);
        $sendingDate = Field::new('toName');
        $toEmail = Field::new('toEmail');
        $status = Field::new('status')->setTemplate('@LleHermes/crud/_status.html.twig');
        $openDate = Field::new('openDate');
        $linkOpening = Field::new('totalLinkOpening')->setLabel('field.nbopenings')->setSortable(false);
        $data = Field::new('data', 'string')->setTemplate('@LleHermes/crud/recipient/_data.html.twig');
        $errorMessage = Field::new('errorMessage');

        if ($key == CrudConfigInterface::INDEX) {
            return [
                $mail,
                $sendingDate,
                $toEmail,
                $status,
                $openDate,
                $linkOpening,
            ];
        } elseif ($key == CrudConfigInterface::SHOW) {
            return [
                $mail,
                $sendingDate,
                $toEmail,
                $status,
                $openDate,
                $linkOpening,
                $errorMessage,
                $data,
            ];
        }

        return [];
    }

    public function getListActions(): array
    {
        $actions = parent::getListActions();
        unset($actions[CrudConfigInterface::ACTION_ADD]);

        $actions[] = ListAction::new(
            'action.batch.resend',
            Path::new('lle_hermes_crudit_recipient_batch_resend'),
            Icon::new('paper-plane'),
        )
            ->setIsBatch()
            ->setForm(BatchResendType::class)
            ->setRole('ROLE_HERMES_RECIPIENT_BATCH_RESEND')
            ->setCssClass('btn btn-sm crudit-batch-dropdown-item dropdown-item crudit-action');

        return $actions;
    }

    public function getItemActions(): array
    {
        $actions = parent::getItemActions();
        unset($actions[CrudConfigInterface::ACTION_EDIT]);
        unset($actions[CrudConfigInterface::ACTION_DELETE]);

        return $actions;
    }

    public function getShowActions(): array
    {
        $actions = parent::getShowActions();
        unset($actions[CrudConfigInterface::ACTION_EDIT]);
        unset($actions[CrudConfigInterface::ACTION_DELETE]);

        $actions[] = ItemAction::new(
            'action.resend',
            new Path('lle_hermes_crudit_recipient_resend'),
            Icon::new('paper-plane')
        )
            ->setDisplayIf(fn(Recipient $recipient) => $this->canBeResent($recipient))
            ->setRole('ROLE_HERMES_RECIPIENT_RESEND')
            ->setCssClass('btn btn-success btn-sm ms-1')
            ->setModal('@LleHermes/modal/_confirm_resend_recipient.html.twig');

        return $actions;
    }

    public function getSublistAction(): array
    {
        $actions = parent::getItemActions();
        unset($actions[CrudConfigInterface::ACTION_EDIT]);
        unset($actions[CrudConfigInterface::ACTION_DELETE]);

        $actions[] = ItemAction::new(
            'action.resend',
            new Path('lle_hermes_crudit_recipient_resend'),
            Icon::new('paper-plane')
        )
            ->setDisplayIf(fn(Recipient $recipient) => $this->canBeResent($recipient))
            ->setRole('ROLE_HERMES_RECIPIENT_RESEND')
            ->setCssClass('btn btn-success btn-sm')
            ->setModal('@LleHermes/modal/_confirm_resend_recipient.html.twig');

        return $actions;
    }

    public function getSublistFields(): array
    {
        $toName = Field::new('toName');
        $toEmail = Field::new('toEmail');
        $status = Field::new('status')->setTemplate('@LleHermes/crud/_status.html.twig');
        $openDate = Field::new('openDate');
        $linkOpening = Field::new('totalLinkOpening')
            ->setLabel('field.nbopeningsLinks')
            ->setSortable(false);

        return [
            $toName,
            $toEmail,
            $status,
            $openDate,
            $linkOpening,
        ];
    }

    public function getDefaultSort(): array
    {
        return [
            ['id', 'ASC'],
        ];
    }

    public function getRootRoute(): string
    {
        return 'lle_hermes_crudit_recipient';
    }

    protected function canBeResent(Recipient $recipient): bool
    {
        $mail = $recipient->getMail() ?? $recipient->getCcMail();

        return $mail !== null && $mail->canResendRecipients();
    }
}
