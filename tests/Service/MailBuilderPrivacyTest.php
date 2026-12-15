<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Service\ConsentManager;
use Lle\HermesBundle\Service\ConsentTokenManager;
use Lle\HermesBundle\Service\MailBuilder;
use Lle\HermesBundle\Service\UnsubscribeManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\LoaderInterface;

/**
 * Only the opening pixel needs the consent of the recipient; the links that count the clicks do not.
 * Audit L1: what the HTML of a template gets written to the public directory.
 */
class MailBuilderPrivacyTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhf'
        . 'DwAChwGA60e6kgAAAABJRU5ErkJggg==';
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private string $root;
    private ?int $maxImages = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hermes-builder-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testARecipientWhoRefusedHasNoPixelButTheLinksAreStillCounted(): void
    {
        $routes = [];
        $html = '<html><body><a href="https://example.test/a">go</a></body></html>';

        $email = $this->build($html, false, $routes);

        $this->assertArrayHasKey('statistics', $routes);
        $this->assertArrayNotHasKey('mail_opened', $routes);
        $this->assertStringContainsString('href="https://app.test/statistics"', (string)$email->getHtmlBody());
        $this->assertStringNotContainsString('<img', (string)$email->getHtmlBody());
    }

    public function testOnlyTheWebLinksAreCounted(): void
    {
        $routes = [];
        $html = '<html><body>'
            . '<a href="https://example.test/a">web</a>'
            . '<a href="mailto:a@example.test">mail</a>'
            . '<a href="tel:+33102030405">tel</a>'
            . '<a href="#top">anchor</a>'
            . '<a href="">empty</a>'
            . '</body></html>';

        $body = (string)$this->build($html, true, $routes)->getHtmlBody();

        $this->assertArrayHasKey('statistics', $routes);
        $this->assertArrayHasKey('mail_opened', $routes);
        $this->assertStringContainsString('href="https://app.test/statistics"', $body);
        foreach (['mailto:a@example.test', 'tel:+33102030405', '#top'] as $kept) {
            $this->assertStringContainsString('href="' . $kept . '"', $body);
        }
    }

    public function testAnImageThatIsOneIsHostedWithItsRealType(): void
    {
        $email = $this->attach(
            '<img src="data:image/png;base64,' . self::PNG . '">'
            . '<img src="data:image/jpg;base64,' . self::GIF . '">',
        );

        $url = 'https://app.test/upload/images/[0-9a-f]{64}';
        $this->assertMatchesRegularExpression(
            '#<img src="' . $url . '\.png"><img src="' . $url . '\.gif">#',
            (string)$email->getHtmlBody(),
        );
        $this->assertCount(2, glob($this->root . '/public/upload/images/*') ?: []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notImages(): iterable
    {
        yield 'php' => [base64_encode('<?php system($_GET["c"]);')];
        yield 'html' => [base64_encode('<script>alert(1)</script>')];
        yield 'not base64' => ['@@@@'];
        yield 'empty' => [''];
        yield 'truncated image' => [substr(self::PNG, 0, 20)];
    }

    /**
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notImages')]
    public function testWhatIsNotAnImageIsNotWritten(string $payload): void
    {
        $html = '<img src="data:image/png;base64,' . $payload . '">';

        $email = $this->attach($html);

        $this->assertSame($html, $email->getHtmlBody());
        $this->assertFalse(is_dir($this->root . '/public/upload/images'));
    }

    public function testAnImageThatIsTooBigIsNotWritten(): void
    {
        $big = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat("\0", MailBuilder::MAX_IMAGE_BYTES + 10));
        $html = '<img src="data:image/png;base64,' . $big . '">';

        $this->assertSame($html, $this->attach($html)->getHtmlBody());
        $this->assertFalse(is_dir($this->root . '/public/upload/images'));
    }

    public function testTheNumberOfImagesIsLimited(): void
    {
        $image = '<img src="data:image/png;base64,' . self::PNG . '">';

        $body = (string)$this->attach(str_repeat($image, MailBuilder::DEFAULT_MAX_IMAGES + 3))->getHtmlBody();

        $this->assertSame(MailBuilder::DEFAULT_MAX_IMAGES, substr_count($body, 'https://app.test/upload/images/'));
        $this->assertSame(3, substr_count($body, 'data:image/png;base64,'));
    }

    public function testTheLimitOfImagesIsConfigurable(): void
    {
        $image = '<img src="data:image/png;base64,' . self::PNG . '">';
        $this->maxImages = 2;

        $body = (string)$this->attach(str_repeat($image, 5))->getHtmlBody();

        $this->assertSame(2, substr_count($body, 'https://app.test/upload/images/'));
        $this->assertSame(3, substr_count($body, 'data:image/png;base64,'));
    }

    public function testAFileThatCannotBeWrittenLeavesTheImageInTheHtml(): void
    {
        mkdir($this->root . '/public/upload', 0755, true);
        file_put_contents($this->root . '/public/upload/images', 'a file, not a directory');
        $html = '<img src="data:image/png;base64,' . self::PNG . '">';

        $this->assertSame($html, $this->attach($html)->getHtmlBody());
    }

    private function attach(string $html): Email
    {
        $email = (new Email())->html($html);
        $routes = [];

        return $this->builder(true, $routes)->attachBase64Img($email, 'app.test');
    }

    /**
     * @param array<string, array<string, mixed>> $routes
     */
    private function build(string $html, bool $consent, array &$routes): Email
    {
        $template = (new Template())->setLibelle('mail')->setSubject('mail')->setCode('MAIL')
            ->setSenderEmail('mail@2le.net')->setStatistics(true);
        $mail = (new Mail())->setId(7)->setTemplate($template)->setSubject('')->setText('')->setHtml($html)
            ->setStatus(Mail::STATUS_SENDING);
        $recipient = (new Recipient())->setId(12)->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);
        $recipient->setMail($mail);

        return $this->builder($consent, $routes)->buildMail($mail, $recipient);
    }

    /**
     * @param array<string, array<string, mixed>> $routes
     */
    private function builder(bool $consent, array &$routes): MailBuilder
    {
        $routes = [];
        $repository = $this->createStub(EntityRepository::class);
        // no native return type before Doctrine ORM 3: a stub would answer null
        $repository->method('findBy')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('persist')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof Link) {
                $entity->setId(34);
            }
        });
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturnCallback(
            static function (string $name, array $parameters) use (&$routes): string {
                $routes[$name] = $parameters;

                return 'https://app.test/' . $name;
            },
        );
        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasConsent')->willReturn($consent);

        return new MailBuilder(
            $em,
            new ParameterBag([
                'lle_hermes.app_secret' => 'secret',
                'lle_hermes.app_domain' => 'app.test',
                'lle_hermes.bounce_user' => 'bounce@2le.net',
                'lle_hermes.root_dir' => $this->root,
                'lle_hermes.upload_path' => '/upload/images/',
            ] + ($this->maxImages === null ? [] : ['lle_hermes.max_base64_images' => $this->maxImages])),
            $router,
            new Environment($this->createStub(LoaderInterface::class)),
            $this->createStub(EntityFileLoader::class),
            $consentManager,
            $this->createStub(ConsentTokenManager::class),
            $this->createStub(UnsubscribeManager::class),
        );
    }
}
