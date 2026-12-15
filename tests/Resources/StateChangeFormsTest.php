<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Resources;

use Lle\CruditBundle\LleCruditBundle;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Audit S7: the confirmations of the back office send a POST with the CSRF token, and the public ones a POST (the
 * token of their URL is what protects them): a prefetch or a scanner that follows the links changes nothing.
 */
class StateChangeFormsTest extends TestCase
{
    public function testTheMailModalsPostWithTheToken(): void
    {
        foreach (['_confirm_send_mail', '_confirm_resend_mail'] as $modal) {
            $html = $this->render('modal/' . $modal . '.html.twig', $this->modalContext(['resource' => new Mail()]));

            $this->assertStringContainsString('<form method="post" action="/mail/action/1"', $html, $modal);
            $this->assertStringContainsString('name="_token" value="crudit-token"', $html, $modal);
            $this->assertStringNotContainsString('<a href="/mail/action/1"', $html, $modal);
        }
    }

    public function testTheRecipientModalPostsWithTheToken(): void
    {
        $html = $this->render(
            'modal/_confirm_resend_recipient.html.twig',
            $this->modalContext(['resource' => new Recipient()]),
        );

        $this->assertStringContainsString('<form method="post" action="/mail/action/1"', $html);
        $this->assertStringContainsString('name="_token" value="crudit-token"', $html);
    }

    public function testTheTestMailFormPostsWithTheToken(): void
    {
        $html = $this->render(
            'crud/mail/_modal_send_testmail.html.twig',
            $this->modalContext(['resource' => (new Mail())->setId(1)]),
        );

        $this->assertStringContainsString('method="POST"', $html);
        $this->assertStringNotContainsString('method="GET"', $html);
        $this->assertStringContainsString('name="_token" value="crudit-token"', $html);
    }

    public function testThePublicUnsubscriptionConfirmationIsAPostForm(): void
    {
        $html = $this->render('unsubscribe/index.html.twig', ['email' => 'a@2le.net', 'token' => 'abc']);

        $this->assertStringContainsString('<form method="post" action="/confirm_unsubscribe"', $html);
        $this->assertStringNotContainsString('<a href="/confirm_unsubscribe"', $html);
        // cancelling changes nothing: it stays a link
        $this->assertStringContainsString('<a href="/cancel_unsubscribe"', $html);
    }

    public function testThePublicConsentChoicesArePostForms(): void
    {
        $html = $this->render('consent/index.html.twig', [
            'email' => 'a@2le.net',
            'acceptUrl' => '/consent/confirm/a@2le.net/1/abc',
            'refuseUrl' => '/consent/confirm/a@2le.net/0/abc',
        ]);

        $this->assertStringContainsString('<form method="post" action="/consent/confirm/a@2le.net/1/abc"', $html);
        $this->assertStringContainsString('<form method="post" action="/consent/confirm/a@2le.net/0/abc"', $html);
        $this->assertStringNotContainsString('<a href="/consent/confirm', $html);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function modalContext(array $extra): array
    {
        $path = new class {
            public string $route = 'action';

            /**
             * @var array<string, mixed>
             */
            public array $params = [];
        };

        return $extra + [
            'id' => 'modal_1',
            'params' => ['id' => 1],
            'action' => new class ($path, $extra['resource']) {
                public function __construct(public object $path, public object $resource)
                {
                }
            },
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): string
    {
        $twig = new Environment(new ChainLoader([
            new ArrayLoader([
                'base.html.twig' => '{% block body %}{% endblock %}',
            ]),
            $this->newFilesystemLoader(),
        ]), ['strict_variables' => false]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $id): string => $id));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => $id . '-token'));
        $twig->addFunction(new TwigFunction(
            'path',
            static fn (string $name, array $parameters = []): string => $name === 'action'
                ? '/mail/action/' . ($parameters['id'] ?? 1)
                : '/' . $name,
        ));

        return $twig->render('@LleHermes/' . $template, $context);
    }

    private function newFilesystemLoader(): FilesystemLoader
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../src/Resources/views', 'LleHermes');
        $cruditDirectory = dirname((string)(new \ReflectionClass(LleCruditBundle::class))->getFileName());
        $loader->addPath($cruditDirectory . '/Resources/views', 'LleCrudit');

        return $loader;
    }
}
