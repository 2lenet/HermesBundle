<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Form\Type;

use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Form\Type\MjmlType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit S2 (L9): what the editor posts is checked before it reaches the entity.
 */
class MjmlTypeTest extends TestCase
{
    private const string MJML = '<mjml><mj-body></mj-body></mjml>';

    public function testAValidContentIsGivenToTheMailAndItsHtml(): void
    {
        $mail = (new Mail())->setHtml('<p>before</p>');
        $content = (string)json_encode(['mjml' => self::MJML, 'html' => ['html' => '<p>compiled</p>']]);
        $form = $this->submit($mail, $content);

        $this->assertTrue($form->isValid());
        $this->assertSame(self::MJML, $mail->getMjml());
        $this->assertSame('<p>compiled</p>', $mail->getHtml());
    }

    #[DataProvider('invalidContents')]
    public function testAnInvalidContentIsRefusedAndTheHtmlIsKept(?string $content): void
    {
        $mail = (new Mail())->setHtml('<p>before</p>');
        $form = $this->submit($mail, $content);

        $this->assertFalse($form->isValid());
        $this->assertSame(MjmlType::ERROR_MESSAGE, $form->getErrors(true)[0]->getMessage());
        $this->assertSame('<p>before</p>', $mail->getHtml());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidContents(): iterable
    {
        yield 'not json' => ['not json'];
        yield 'empty' => [''];
        yield 'missing field' => ['{"mjml":"x"}'];
        yield 'html is not an object' => ['{"mjml":"x","html":"<p>x</p>"}'];
        yield 'mjml is not a string' => ['{"mjml":["x"],"html":{"html":"<p>x</p>"}}'];
        yield 'json scalar' => ['42'];
    }

    private function submit(Mail $mail, ?string $content): FormInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new MjmlType($translator)], []))
            ->getFormFactory();

        $form = $factory->createBuilder(FormType::class, $mail, ['data_class' => Mail::class])
            ->add('mjml', MjmlType::class)
            ->getForm();
        $form->submit(['mjml' => $content]);

        return $form;
    }
}
