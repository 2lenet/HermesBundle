<?php

declare(strict_types=1);

namespace App\Tests\Form;

use Lle\CruditBundle\Form\Type\GedmoTranslatableType;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Form\MailType;
use Lle\HermesBundle\Form\PersonalizedTemplateType;
use Lle\HermesBundle\Form\TemplateType;
use Lle\HermesBundle\Form\Type\MailHtmlType;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * The CKEditor field of the templates and mails is MailHtmlType (HTML not filtered), also when the templates are
 * translatable: GedmoTranslatableType does not pass the options to its fields, only their class.
 */
class MailHtmlFieldTest extends TestCase
{
    private const string HTML_FIELD = 'html';

    public static function provideForms(): iterable
    {
        $template = new Template();
        $template->setType(Template::TYPE_CKEDITOR);
        $mail = (new Mail())->setTemplate($template);

        yield 'template' => [static fn(bool $translatable) => new TemplateType($translatable), $template];
        yield 'personalized template' => [
            static fn(bool $translatable, TestCase $test) => new PersonalizedTemplateType(
                $test->createStub(MultiTenantManager::class),
                $translatable,
            ),
            $template,
        ];
        yield 'mail' => [static fn(bool $translatable) => new MailType(), $mail];
    }

    #[DataProvider('provideForms')]
    public function testTheHtmlFieldIsNotFiltered(callable $newForm, object $data): void
    {
        $htmlField = $this->buildHtmlField($newForm(false, $this), $data);

        $this->assertSame(MailHtmlType::class, $htmlField['type']);
    }

    #[DataProvider('provideForms')]
    public function testTheTranslatableHtmlFieldIsNotFiltered(callable $newForm, object $data): void
    {
        $htmlField = $this->buildHtmlField($newForm(true, $this), $data);

        $type = $htmlField['type'] === GedmoTranslatableType::class
            ? $htmlField['options']['fields_class']
            : $htmlField['type'];
        $this->assertSame(MailHtmlType::class, $type);
    }

    /**
     * @return array{type: ?string, options: array<string, mixed>}
     */
    private function buildHtmlField(AbstractType $form, object $data): array
    {
        $fields = [];
        $builder = $this->createStub(FormBuilderInterface::class);
        $builder->method('add')->willReturnCallback(
            function (string $name, ?string $type = null, array $options = []) use (&$fields, $builder) {
                $fields[$name] = ['type' => $type, 'options' => $options];

                return $builder;
            }
        );

        $form->buildForm($builder, ['data' => $data]);

        $this->assertArrayHasKey(self::HTML_FIELD, $fields);

        return $fields[self::HTML_FIELD];
    }
}
