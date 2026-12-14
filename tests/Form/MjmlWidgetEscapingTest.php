<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Form;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Audit S2: the MJML source of a template or of a mail is written by users of the back office: the edit page must
 * show it as text, never as markup (stored XSS in the session of the administrator who opens the form).
 */
class MjmlWidgetEscapingTest extends TestCase
{
    private const string PAYLOAD = '<mjml><mj-body><img src=x onerror=alert(1)></mj-body></mjml>';

    public function testTheStoredMjmlIsNotWrittenAsMarkup(): void
    {
        $output = $this->renderWidget(self::PAYLOAD);

        $this->assertStringNotContainsString('<img', $output);
        $this->assertStringNotContainsString('onerror=alert(1)>', $output);
    }

    public function testTheStoredMjmlIsStillSentToTheEditor(): void
    {
        $output = $this->renderWidget(self::PAYLOAD);

        $this->assertStringContainsString('&lt;img src=x', $output);
    }

    public function testAnEmptyFieldStartsFromTheDefaultMjml(): void
    {
        $output = $this->renderWidget('');

        $this->assertStringContainsString('data-mjml="&lt;mjml&gt;&lt;mj-body&gt;&lt;mj-section&gt;', $output);
    }

    private function renderWidget(string $value): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../src/Resources/views'));

        return $twig->load('form/custom_types.html.twig')->renderBlock('lle_hermes_mjml_widget', [
            'id' => 'template_mjml',
            'full_name' => 'template[mjml]',
            'value' => $value,
        ]);
    }
}
