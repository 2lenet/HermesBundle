<?php

declare(strict_types=1);

namespace App\Tests\Form\Type;

use FOS\CKEditorBundle\Config\CKEditorConfigurationInterface;
use FOS\CKEditorBundle\Form\Type\CKEditorType as FosCKEditorType;
use Lle\CruditBundle\Contracts\SanitizerInterface;
use Lle\CruditBundle\Form\Type\CKEditorType;
use Lle\HermesBundle\Form\Type\MailHtmlType;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;

/**
 * Crudit 1.23 filters the HTML of CKEditorType with HTMLPurifier: a mail template would lose its <style>,
 * its Twig between table rows and its href="{{ link }}". The mail HTML is written by administrators: not filtered.
 */
class MailHtmlTypeTest extends TypeTestCase
{
    private const string TEMPLATE_HTML = '<style>p { color: red; }</style>'
        . '<table>{% for line in lines %}<tr><td>{{ line }}</td></tr>{% endfor %}</table>'
        . '<a href="{{ link }}" onclick="track()">{{ label }}</a>';

    private SanitizerInterface&MockObject $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = $this->createMock(SanitizerInterface::class);

        parent::setUp();
    }

    protected function getExtensions(): array
    {
        return [
            new PreloadedExtension([
                new FosCKEditorType($this->createStub(CKEditorConfigurationInterface::class)),
                new CKEditorType($this->sanitizer),
                new MailHtmlType(),
            ], []),
        ];
    }

    public function testTheHtmlIsKeptAsWritten(): void
    {
        $this->sanitizer->expects($this->never())->method('sanitize');
        $form = $this->factory->create(MailHtmlType::class);

        $form->submit(self::TEMPLATE_HTML);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(self::TEMPLATE_HTML, $form->getData());
    }

    public function testItIsACKEditorField(): void
    {
        $form = $this->factory->create(MailHtmlType::class);

        $this->assertInstanceOf(CKEditorType::class, $form->getConfig()->getType()->getParent()?->getInnerType());
        $this->assertFalse($form->getConfig()->getOption('sanitize'));
    }
}
