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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\LoaderInterface;

/**
 * Audit Q1: the links that count the clicks are found in the tags, not by a regular expression over the whole HTML,
 * and the links of a mail are looked for once.
 */
class MailBuilderLinksTest extends TestCase
{
    private int $nextId = 100;

    /** @var array<int, array<string, mixed>> */
    private array $routes = [];

    /**
     * @return iterable<string, array{string, string}> the tag, and the URL it points to
     */
    public static function anchors(): iterable
    {
        yield 'double quotes' => ['<a href="https://example.test/a">go</a>', 'https://example.test/a'];
        yield 'single quotes' => ["<a href='https://example.test/a'>go</a>", 'https://example.test/a'];
        yield 'no quotes' => ['<a href=https://example.test/a>go</a>', 'https://example.test/a'];
        yield 'upper case' => ['<A HREF="https://example.test/a">go</A>', 'https://example.test/a'];
        yield 'spaces around the sign' => ['<a href = "https://example.test/a">go</a>', 'https://example.test/a'];
        yield 'on several lines' => [
            "<a\n    class=\"btn\"\n    href=\"https://example.test/a\"\n    target=\"_blank\"\n>go</a>",
            'https://example.test/a',
        ];
        yield 'a > in another attribute' => [
            '<a title="a > b" href="https://example.test/a">go</a>',
            'https://example.test/a',
        ];
        yield 'an href in another value' => [
            '<a data-x=" href=https://evil.test/" href="https://example.test/a">go</a>',
            'https://example.test/a',
        ];
        yield 'no closing tag' => ['<a href="https://example.test/a">go', 'https://example.test/a'];
        yield 'an image inside' => [
            '<a href="https://example.test/a"><img src="x.png" alt=""></a>',
            'https://example.test/a',
        ];
    }

    #[DataProvider('anchors')]
    public function testTheTargetOfAnyWellFormedLinkIsCounted(string $anchor, string $target): void
    {
        $html = $this->build('<p>' . $anchor . '</p>');

        $this->assertCount(1, $this->routes);
        $this->assertSame($target, $this->routes[0]['fallback']);
        $this->assertMatchesRegularExpression('#href\s*=\s*"https://app\.test/statistics\?#i', $html);
        $this->assertStringNotContainsString($target, $html);
        $this->assertStringStartsWith('<p>', $html);
    }

    public function testWhatIsNotAnHrefIsLeftByteForByte(): void
    {
        $anchor = "<a\n  class=\"btn\"  style='color:red'\n  href=\"https://example.test/a\"\n"
            . '  target="_blank">go</a>';

        $html = $this->build('<p>' . $anchor . '</p><!--[if mso]><v:roundrect href="https://mso.test/"><![endif]-->');

        $this->assertStringContainsString(
            "<a\n  class=\"btn\"  style='color:red'\n  href=\"https://app.test/statistics?",
            $html,
        );
        $this->assertStringContainsString(
            'target="_blank">go</a></p><!--[if mso]><v:roundrect href="https://mso.test/"><![endif]-->',
            $html,
        );
        $this->assertCount(1, $this->routes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notCounted(): iterable
    {
        yield 'mailto' => ['<a href="mailto:a@example.test">m</a>'];
        yield 'tel' => ['<a href="tel:+33102030405">t</a>'];
        yield 'anchor' => ['<a href="#top">a</a>'];
        yield 'relative' => ['<a href="/page">r</a>'];
        yield 'empty' => ['<a href="">e</a>'];
        yield 'no href' => ['<a name="x">n</a>'];
        yield 'href without value' => ['<a href>n</a>'];
        yield 'unsubscription' => ['<a href="https://app.test/hermes/unsubscribe/x/y">u</a>'];
        yield 'consent' => ['<a href="https://app.test/hermes/consent/x/y">c</a>'];
        yield 'an abbr is not a link' => ['<abbr title="x" href="https://example.test/">a</abbr>'];
        yield 'too long for Link::$url' => ['<a href="https://example.test/' . '%LONG%' . '">l</a>'];
    }

    #[DataProvider('notCounted')]
    public function testOnlyTheLinksThatCanBeCountedAre(string $anchor): void
    {
        $anchor = str_replace('%LONG%', str_repeat('a', 300), $anchor);

        $html = $this->build($anchor);

        $this->assertSame($anchor, $html);
        $this->assertSame([], $this->routes);
    }

    public function testAnEntityInTheUrlIsDecodedAndTheLinkIsFoundAgain(): void
    {
        $existing = (new Link())->setUrl('https://example.test/a?x=1&y=2');
        (new \ReflectionProperty(Link::class, 'id'))->setValue($existing, 41);
        $em = $this->entityManager([$existing]);
        $em->expects($this->never())->method('persist');

        $html = $this->build('<a href="https://example.test/a?x=1&amp;y=2">go</a>', $em);

        $this->assertSame(41, $this->routes[0]['link']);
        $this->assertSame('https://example.test/a?x=1&y=2', $this->routes[0]['fallback']);
        // the URL of the attribute is escaped
        $this->assertStringNotContainsString('&y', str_replace('&amp;', '', $html));
    }

    public function testTheLinksOfAMailAreLookedForOnceAndSavedWithOneFlush(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('findBy')->willReturn([]);
        $em = $this->entityManager([], $repository);
        $em->expects($this->exactly(3))->method('persist');
        $em->expects($this->once())->method('flush');
        $builder = $this->builder($em);
        $mail = $this->mail('<a href="https://example.test/1">1</a><a href="https://example.test/2">2</a>'
            . '<a href="https://example.test/1">1 again</a><a href="https://example.test/3">3</a>');

        $builder->buildMail($mail, $this->recipient($mail, 1));
        $builder->buildMail($mail, $this->recipient($mail, 2));
        $builder->buildMail($mail, $this->recipient($mail, 3));

        $this->assertCount(12, $this->routes);
    }

    public function testEachLinkKeepsItsOwnIdForEachRecipient(): void
    {
        $this->build('<a href="https://example.test/1">1</a><a href="https://example.test/2">2</a>');

        $this->assertNotSame($this->routes[0]['link'], $this->routes[1]['link']);
        $this->assertSame('https://example.test/1', $this->routes[0]['fallback']);
        $this->assertSame('https://example.test/2', $this->routes[1]['fallback']);
    }

    /**
     * @param array<int, Link> $links
     */
    private function entityManager(
        array $links = [],
        ?EntityRepository $repository = null,
    ): EntityManagerInterface&MockObject {
        if ($repository === null) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('findBy')->willReturn($links);
        }
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof Link) {
                (new \ReflectionProperty(Link::class, 'id'))->setValue($entity, $this->nextId++);
            }
        });

        return $em;
    }

    private function mail(string $html): Mail
    {
        $template = (new Template())->setLibelle('mail')->setSubject('mail')->setCode('MAIL')
            ->setSenderEmail('mail@2le.net')->setStatistics(true);

        return (new Mail())->setId(7)->setTemplate($template)->setSubject('')->setText('')->setHtml($html)
            ->setStatus(Mail::STATUS_SENDING);
    }

    private function recipient(Mail $mail, int $id): Recipient
    {
        $recipient = (new Recipient())->setId($id)->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);
        $recipient->setMail($mail);

        return $recipient;
    }

    private function build(string $html, ?EntityManagerInterface $em = null): string
    {
        $this->routes = [];
        $mail = $this->mail('<html><body>' . $html . '</body></html>');

        $body = (string)$this->builder($em ?? $this->entityManager())->buildMail($mail, $this->recipient($mail, 12))
            ->getHtmlBody();

        return substr($body, strlen('<html><body>'), -strlen('</body></html>') - $this->pixelLength($body));
    }

    /**
     * The opening pixel is added before the closing body tag when the recipient has the consent.
     */
    private function pixelLength(string $body): int
    {
        $found = preg_match('#<img src="[^"]*mail_opened[^"]*" alt="" />(?=</body>)#', $body, $match);

        return $found ? strlen($match[0]) : 0;
    }

    private function builder(EntityManagerInterface $em): MailBuilder
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturnCallback(function (string $name, array $parameters): string {
            if ($name === 'statistics') {
                $this->routes[] = $parameters;

                return 'https://app.test/statistics?r=' . $parameters['recipient'] . '&l=' . $parameters['link'];
            }

            return 'https://app.test/' . $name;
        });
        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasConsent')->willReturn(false);

        return new MailBuilder(
            $em,
            new ParameterBag([
                'lle_hermes.app_secret' => 'a-secret-of-its-own',
                'lle_hermes.app_domain' => 'app.test',
                'lle_hermes.bounce_user' => 'bounce@2le.net',
                'lle_hermes.root_dir' => '/tmp',
            ]),
            $router,
            new Environment($this->createStub(LoaderInterface::class)),
            $this->createStub(EntityFileLoader::class),
            $consentManager,
            $this->createStub(ConsentTokenManager::class),
            $this->createStub(UnsubscribeManager::class),
        );
    }
}
