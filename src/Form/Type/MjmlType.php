<?php

namespace Lle\HermesBundle\Form\Type;

use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Contracts\TemplateInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class MjmlType extends AbstractType
{
    public const TRANSLATION_DOMAIN = 'LleHermesBundle';
    public const ERROR_MESSAGE = 'validator.mjml.invalid';

    public function __construct(
        protected readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * The field receives what the editor writes in the hidden input: a JSON `{"mjml": "…", "html": {"html": "…"}}`,
     * the compiled HTML being given to the template or the mail that owns the field. Anything else is refused: the
     * entity is left as it was, and the form shows an error.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) {
            $content = $this->decode($event->getData());

            if ($content === null) {
                $event->getForm()->addError(new FormError($this->translator->trans(
                    self::ERROR_MESSAGE,
                    [],
                    self::TRANSLATION_DOMAIN,
                )));
                $event->setData(null);

                return;
            }

            if (
                $event->getForm()->getParent() instanceof FormInterface
                && $event->getForm()->getParent()->getParent() instanceof FormInterface
            ) {
                $parentForm = $event->getForm()->getParent()->getParent();
            } else {
                $parentForm = $event->getForm()->getParent();
            }
            /** @var FormInterface $parentForm */
            $owner = $parentForm->getData();
            if ($owner instanceof Mail || $owner instanceof TemplateInterface) {
                $owner->setHtml($content['html']);
            }

            $event->setData($content['mjml']);
        });
    }

    /**
     * @return array{mjml: string, html: string}|null
     */
    private function decode(mixed $data): ?array
    {
        if (!is_string($data)) {
            return null;
        }

        $decoded = json_decode($data, true);
        if (!is_array($decoded)) {
            return null;
        }

        $mjml = $decoded['mjml'] ?? null;
        $html = is_array($decoded['html'] ?? null) ? ($decoded['html']['html'] ?? null) : null;
        if (!is_string($mjml) || !is_string($html)) {
            return null;
        }

        return ['mjml' => $mjml, 'html' => $html];
    }

    public function getParent(): string
    {
        return TextType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'lle_hermes_mjml';
    }
}
