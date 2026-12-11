<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Form\Type;

use Lle\CruditBundle\Form\Type\CKEditorType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * CKEditor field of the mail HTML, without the HTMLPurifier filter of Crudit (1.23): a mail template keeps its
 * <style>, its Twig between table rows and its href="{{ link }}".
 *
 * The HTML is not filtered anywhere: the Twig sandbox (MailTwigEnvironment) limits what the template reaches in the
 * application, not the HTML or JavaScript it contains. Users with ROLE_HERMES_PERSONALIZED_TEMPLATE_EDIT or
 * ROLE_HERMES_MAIL_EDIT write it, not only administrators: the back-office previews show it in an <iframe sandbox>,
 * where its scripts do not run.
 *
 * A type rather than the option: GedmoTranslatableType (translatable templates) only passes the class to its fields.
 */
class MailHtmlType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('sanitize', false);
    }

    public function getParent(): string
    {
        return CKEditorType::class;
    }
}
