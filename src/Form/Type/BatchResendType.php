<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Form of the batch "resend" actions of the mails and of the recipients.
 *
 * Crudit fills `ids` (comma separated) and `all_page` (0 or 1) with its JavaScript when the form is sent, and a form
 * carries the CSRF token that a link, which only reads the ids from its URL, could not.
 */
class BatchResendType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('ids', HiddenType::class, ['label' => false, 'required' => false])
            ->add('all_page', HiddenType::class, ['label' => false, 'required' => false]);
    }

    public function getBlockPrefix(): string
    {
        return 'lle_hermes_batch_resend';
    }
}
