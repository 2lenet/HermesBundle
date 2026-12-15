<?php

namespace App\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Entity\TypeTemplate;
use Lle\HermesBundle\Service\ConsentManager;
use Lle\HermesBundle\Service\ConsentTokenManager;
use Lle\HermesBundle\Service\MailBuilder;
use Lle\HermesBundle\Service\TrackingUrlSigner;
use Lle\HermesBundle\Service\UnsubscribeManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\HtmlToTextConverter\HtmlToTextConverterInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\LoaderInterface;

class MailBuilderTest extends TestCase
{
    public function testCustomBounceEmail(): void
    {
        $template = new Template();
        $template
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderName('mail')
            ->setSenderEmail('mail@2le.net')
            ->setText('hi')
            ->setHtml('hi in but in html')
            ->setCustomBounceEmail('bounce@2le.net');

        $recipient = new Recipient();
        $recipient
            ->setId(69)
            ->setToName('recipient')
            ->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);

        $mail = new Mail();
        $mail
            ->setId(69)
            ->setTemplate($template)
            ->setSubject('')
            ->setStatus(Mail::STATUS_SENDING);
        $recipient->setMail($mail);

        $bag = $this->createMock(ParameterBagInterface::class);
        $bag->method('get')->willReturn('parameter@2le.net');
        $loader = $this->createMock(LoaderInterface::class);
        $twig = new Environment($loader);

        $builder = new MailBuilder(
            $this->createMock(EntityManagerInterface::class),
            $bag,
            $this->createMock(RouterInterface::class),
            $twig,
            $this->createMock(EntityFileLoader::class),
            $this->createMock(ConsentManager::class),
            $this->createMock(ConsentTokenManager::class),
            $this->createMock(UnsubscribeManager::class),
        );

        $email = $builder->buildMail($mail, $recipient);

        /** @var Address $returnPath */
        $returnPath = $email->getReturnPath();

        $this->assertEquals('bounce@2le.net', $returnPath->getAddress());
    }

    public function testTheReturnPathIsSignedWhenTheBounceSignatureIsOn(): void
    {
        $template = (new Template())
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderName('mail')
            ->setSenderEmail('mail@2le.net')
            ->setText('hi')
            ->setHtml('hi');
        $mail = (new Mail())->setId(1)->setTemplate($template)->setSubject('')->setStatus(Mail::STATUS_SENDING);
        $recipient = (new Recipient())->setId(69)->setToEmail('recipient@2le.net')->setMail($mail);
        $parameters = new ParameterBag([
            'lle_hermes.app_secret' => 'secret',
            'lle_hermes.app_domain' => 'app.test',
            'lle_hermes.bounce_user' => 'bounce@2le.net',
            'lle_hermes.bounce_verp' => true,
            'lle_hermes.root_dir' => '/tmp',
        ]);
        $builder = new MailBuilder(
            $this->createStub(EntityManagerInterface::class),
            $parameters,
            $this->createStub(RouterInterface::class),
            new Environment($this->createStub(LoaderInterface::class)),
            $this->createStub(EntityFileLoader::class),
            $this->createStub(ConsentManager::class),
            $this->createStub(ConsentTokenManager::class),
            $this->createStub(UnsubscribeManager::class),
        );

        /** @var Address $returnPath */
        $returnPath = $builder->buildMail($mail, $recipient)->getReturnPath();

        $this->assertMatchesRegularExpression('/^bounce\+r69\.[0-9a-f]{20}@2le\.net$/', $returnPath->getAddress());
    }

    public function testUnsubscribeLinkContainsTemplateType(): void
    {
        $typeTemplate = new TypeTemplate();
        $typeTemplate->setCode('COMMERCIAL')->setLabel('Commercial');

        $template = new Template();
        $template
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderEmail('mail@2le.net')
            ->setText('hi')
            ->setHtml('hi in html')
            ->setUnsubscriptions(true)
            ->setTypeTemplate($typeTemplate);

        $recipient = new Recipient();
        $recipient
            ->setId(1)
            ->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);

        $mail = new Mail();
        $mail
            ->setId(1)
            ->setTemplate($template)
            ->setSubject('')
            ->setStatus(Mail::STATUS_SENDING);
        $recipient->setMail($mail);

        $bag = $this->createMock(ParameterBagInterface::class);
        $bag->method('get')->willReturn('parameter@2le.net');

        $router = $this->createMock(RouterInterface::class);
        $router->expects(self::once())
            ->method('generate')
            ->with('unsubscribe', self::callback(function (array $parameters): bool {
                return $parameters['email'] === 'recipient@2le.net'
                    && $parameters['type'] === 'COMMERCIAL'
                    && $parameters['token'] === 'signed-token';
            }))
            ->willReturn('https://domain/hermes/unsubscribe');

        $unsubscribeManager = $this->createMock(UnsubscribeManager::class);
        $unsubscribeManager->expects(self::once())
            ->method('getToken')
            ->with('recipient@2le.net', $typeTemplate)
            ->willReturn('signed-token');

        $builder = new MailBuilder(
            $this->createMock(EntityManagerInterface::class),
            $bag,
            $router,
            new Environment($this->createMock(LoaderInterface::class)),
            $this->createMock(EntityFileLoader::class),
            $this->createMock(ConsentManager::class),
            $this->createMock(ConsentTokenManager::class),
            $unsubscribeManager,
        );

        $builder->buildMail($mail, $recipient);
    }

    public function testReplyToUsesMailSenderWhenSet(): void
    {
        $template = new Template();
        $template
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderName('No Reply')
            ->setSenderEmail('no-reply@2le.net')
            ->setText('hi')
            ->setHtml('hi in but in html');

        $recipient = new Recipient();
        $recipient
            ->setId(69)
            ->setToName('recipient')
            ->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);

        $mail = new Mail();
        $mail
            ->setId(69)
            ->setTemplate($template)
            ->setSubject('')
            ->setSenderName('Visiteur')
            ->setSenderEmail('visiteur@2le.net')
            ->setStatus(Mail::STATUS_SENDING);
        $recipient->setMail($mail);

        $bag = $this->createMock(ParameterBagInterface::class);
        $bag->method('get')->willReturn('parameter@2le.net');
        $loader = $this->createMock(LoaderInterface::class);
        $twig = new Environment($loader);

        $builder = new MailBuilder(
            $this->createMock(EntityManagerInterface::class),
            $bag,
            $this->createMock(RouterInterface::class),
            $twig,
            $this->createMock(EntityFileLoader::class),
            $this->createMock(ConsentManager::class),
            $this->createMock(ConsentTokenManager::class),
            $this->createMock(UnsubscribeManager::class),
        );

        $email = $builder->buildMail($mail, $recipient);

        /** @var Address $from */
        $from = $email->getFrom()[0];
        /** @var Address $replyTo */
        $replyTo = $email->getReplyTo()[0];

        $this->assertEquals('no-reply@2le.net', $from->getAddress());
        $this->assertEquals('visiteur@2le.net', $replyTo->getAddress());
        $this->assertEquals('Visiteur', $replyTo->getName());
    }

    public function testReplyToFallsBackToTemplateWhenMailSenderNotSet(): void
    {
        $template = new Template();
        $template
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderName('No Reply')
            ->setSenderEmail('no-reply@2le.net')
            ->setText('hi')
            ->setHtml('hi in but in html');

        $recipient = new Recipient();
        $recipient
            ->setId(69)
            ->setToName('recipient')
            ->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);

        $mail = new Mail();
        $mail
            ->setId(69)
            ->setTemplate($template)
            ->setSubject('')
            ->setStatus(Mail::STATUS_SENDING);
        $recipient->setMail($mail);

        $bag = $this->createMock(ParameterBagInterface::class);
        $bag->method('get')->willReturn('parameter@2le.net');
        $loader = $this->createMock(LoaderInterface::class);
        $twig = new Environment($loader);

        $builder = new MailBuilder(
            $this->createMock(EntityManagerInterface::class),
            $bag,
            $this->createMock(RouterInterface::class),
            $twig,
            $this->createMock(EntityFileLoader::class),
            $this->createMock(ConsentManager::class),
            $this->createMock(ConsentTokenManager::class),
            $this->createMock(UnsubscribeManager::class),
        );

        $email = $builder->buildMail($mail, $recipient);

        /** @var Address $replyTo */
        $replyTo = $email->getReplyTo()[0];

        $this->assertEquals('no-reply@2le.net', $replyTo->getAddress());
    }

    public function testTextIsGeneratedFromRenderedHtml(): void
    {
        $converter = $this->createMock(HtmlToTextConverterInterface::class);
        $converter->expects(self::once())
            ->method('convert')
            ->with('<p>Bonjour Somia, <a href="https://2le.net">voir</a></p>', 'utf-8')
            ->willReturn('Bonjour Somia, [voir](https://2le.net)');

        $email = $this->buildMailWithContent(
            'Old text',
            '<p>Bonjour {{ name }}, <a href="https://2le.net">voir</a></p>',
            $converter,
        );

        $this->assertEquals('Bonjour Somia, [voir](https://2le.net)', $email->getTextBody());
    }

    public function testTextIsKeptWithoutHtml(): void
    {
        $converter = $this->createMock(HtmlToTextConverterInterface::class);
        $converter->expects(self::never())->method('convert');

        $email = $this->buildMailWithContent('Hello {{ name }}', '', $converter);

        $this->assertEquals('Hello Somia', $email->getTextBody());
    }

    public function testDefaultConverterGeneratesText(): void
    {
        $email = $this->buildMailWithContent(
            '',
            '<html><head><style>p {}</style></head><body><p>Bonjour {{ name }}</p></body></html>',
        );

        $this->assertStringContainsString('Bonjour Somia', (string)$email->getTextBody());
        $this->assertStringNotContainsString('<p>', (string)$email->getTextBody());
        $this->assertStringNotContainsString('p {}', (string)$email->getTextBody());
    }

    /**
     * Audit S1/S5: the tracking URLs carry a signature of their ids, which covers the fallback URL.
     */
    public function testTrackingUrlsAreSignedAndTheFallbackIsPartOfTheSignature(): void
    {
        $signer = new TrackingUrlSigner(new ParameterBag(['lle_hermes.app_secret' => 'secret']));

        $template = (new Template())->setLibelle('mail')->setSubject('mail')->setCode('MAIL')
            ->setSenderEmail('mail@2le.net')->setStatistics(true);
        $mail = (new Mail())->setId(7)->setTemplate($template)->setSubject('')->setText('')
            ->setHtml('<p><a href="https://example.test/a?x=1&amp;y=2">go</a></p>')
            ->setStatus(Mail::STATUS_SENDING);
        $recipient = (new Recipient())->setId(12)->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);
        $recipient->setMail($mail);

        $repository = $this->createStub(\Doctrine\ORM\EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        // no native return type before Doctrine ORM 3: a stub would answer null
        $repository->method('findBy')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('persist')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof Link) {
                $entity->setId(34);
            }
        });

        $generated = [];
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new \Symfony\Component\Routing\RequestContext());
        $router->method('generate')->willReturnCallback(
            static function (string $name, array $parameters) use (&$generated): string {
                $generated[$name] = $parameters;

                return 'https://app.test/' . $name;
            },
        );

        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasConsent')->willReturn(true);
        $consentTokenManager = $this->createStub(ConsentTokenManager::class);
        $consentTokenManager->method('getToken')->willReturn('token');

        $builder = new MailBuilder(
            $em,
            new ParameterBag([
                'lle_hermes.app_secret' => 'secret',
                'lle_hermes.app_domain' => 'app.test',
                'lle_hermes.bounce_user' => 'bounce@2le.net',
                'lle_hermes.root_dir' => '/tmp',
            ]),
            $router,
            new Environment($this->createStub(LoaderInterface::class)),
            $this->createStub(EntityFileLoader::class),
            $consentManager,
            $consentTokenManager,
            $this->createStub(UnsubscribeManager::class),
            null,
            $signer,
        );
        $builder->buildMail($mail, $recipient);

        $this->assertSame(
            [
                'recipient' => 12,
                'link' => 34,
                'fallback' => 'https://example.test/a?x=1&y=2',
                's' => $signer->signLink(12, 34, 'https://example.test/a?x=1&y=2'),
            ],
            $generated['statistics'],
        );
        $this->assertSame(['recipient' => 12, 's' => $signer->signOpening(12)], $generated['mail_opened']);
    }

    private function buildMailWithContent(
        string $text,
        string $html,
        ?HtmlToTextConverterInterface $converter = null,
    ): Email {
        $template = new Template();
        $template
            ->setLibelle('mail')
            ->setSubject('mail')
            ->setCode('MAIL')
            ->setSenderEmail('mail@2le.net');

        $recipient = new Recipient();
        $recipient
            ->setId(1)
            ->setToEmail('recipient@2le.net')
            ->setStatus(Recipient::STATUS_SENDING);

        $mail = new Mail();
        $mail
            ->setId(1)
            ->setTemplate($template)
            ->setSubject('')
            ->setText($text)
            ->setHtml($html)
            ->setData(['name' => 'Somia'])
            ->setStatus(Mail::STATUS_SENDING);
        $recipient->setMail($mail);

        $bag = $this->createMock(ParameterBagInterface::class);
        $bag->method('get')->willReturn('parameter@2le.net');

        $builder = new MailBuilder(
            $this->createMock(EntityManagerInterface::class),
            $bag,
            $this->createMock(RouterInterface::class),
            new Environment($this->createMock(LoaderInterface::class)),
            $this->createMock(EntityFileLoader::class),
            $this->createMock(ConsentManager::class),
            $this->createMock(ConsentTokenManager::class),
            $this->createMock(UnsubscribeManager::class),
            $converter,
        );

        return $builder->buildMail($mail, $recipient);
    }
}
