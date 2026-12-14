<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Controller\StatisticsController;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Repository\LinkOpeningRepository;
use Lle\HermesBundle\Service\TrackingUrlSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Audit S1 and S5: the public tracking route must not be a way to read the URL of any link, nor an open redirect.
 */
class StatisticsControllerTest extends TestCase
{
    private const string PRIVATE_URL = 'https://app.example.test/public/checkin/fr/1/0123456789abcdef/';

    public function testAMissingRecipientNeverRedirectsToAnExternalFallback(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em, $this->newSigner());
        $request = new Request(['fallback' => 'https://evil.example/phish']);

        try {
            $response = $controller->statistics($request, null, null);
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertStringNotContainsString('evil.example', $response->getTargetUrl());
    }

    public function testALinkOfAnotherMailIsNotFollowedForTheRecipient(): void
    {
        $recipientMail = new Mail();
        $otherMail = new Mail();
        $recipient = (new Recipient())->setMail($recipientMail);
        $link = (new Link())->setMail($otherMail)->setUrl(self::PRIVATE_URL);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em, $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(new Request(), $recipient, $link);
    }

    public function testALinkOfTheMailOfTheRecipientIsStillFollowed(): void
    {
        $mail = new Mail();
        $recipient = (new Recipient())->setMail($mail);
        $link = (new Link())->setMail($mail)->setUrl(self::PRIVATE_URL);

        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        $response = $controller->statistics(new Request(), $recipient, $link);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    public function testALinkOfTheMailOfACcRecipientIsStillFollowed(): void
    {
        $mail = new Mail();
        $recipient = (new Recipient())->setCcMail($mail);
        $link = (new Link())->setMail($mail)->setUrl(self::PRIVATE_URL);

        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        $response = $controller->statistics(new Request(), $recipient, $link);

        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    public function testASignedUrlIsFollowed(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $signature = $this->newSigner()->signLink(12, 34);
        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        $response = $controller->statistics(new Request(['s' => $signature]), $recipient, $link);

        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    public function testASignatureOfAnotherLinkIsRefused(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $signature = $this->newSigner()->signLink(12, 35);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em, $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(new Request(['s' => $signature]), $recipient, $link);
    }

    public function testAnEmptyOrArraySignatureIsRefused(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        foreach (['', 'abc'] as $signature) {
            try {
                $controller->statistics(new Request(['s' => $signature]), $recipient, $link);
                $this->fail('A wrong signature must be refused.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnUnsignedUrlIsRefusedAfterTheLegacyDay(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $controller = new StatisticsController(
            $this->newEntityManager(),
            $this->newSigner('2027-01-31', '2027-02-01 08:00:00'),
        );

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(new Request(), $recipient, $link);
    }

    public function testAnUnsignedUrlIsStillAcceptedUntilTheLegacyDay(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $controller = new StatisticsController(
            $this->newEntityManager(),
            $this->newSigner('2027-01-31', '2027-01-31 08:00:00'),
        );

        $response = $controller->statistics(new Request(), $recipient, $link);

        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    public function testASignedUrlWithAnotherMailIsStillRefused(): void
    {
        $recipient = (new Recipient())->setId(12)->setMail(new Mail());
        $link = (new Link())->setId(34)->setMail(new Mail())->setUrl(self::PRIVATE_URL);
        $signature = $this->newSigner()->signLink(12, 34);
        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(new Request(['s' => $signature]), $recipient, $link);
    }

    public function testASignedFallbackIsFollowedWhenTheLinkNoLongerExists(): void
    {
        $target = 'https://example.test/page?a=1&b=2';
        $signature = $this->newSigner()->signLink(12, 34, $target);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em, $this->newSigner());

        $response = $controller->statistics(
            $this->newRequest(['s' => $signature, 'fallback' => $target]),
            null,
            null,
        );

        $this->assertSame($target, $response->getTargetUrl());
    }

    public function testASignatureDoesNotCoverAnotherFallback(): void
    {
        $signature = $this->newSigner()->signLink(12, 34, 'https://example.test/page');
        $controller = new StatisticsController($this->createStub(EntityManagerInterface::class), $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(
            $this->newRequest(['s' => $signature, 'fallback' => 'https://evil.example/phish']),
            null,
            null,
        );
    }

    public function testASignatureOfAnotherLinkDoesNotCoverTheFallback(): void
    {
        $target = 'https://example.test/page';
        $signature = $this->newSigner()->signLink(12, 35, $target);
        $controller = new StatisticsController($this->createStub(EntityManagerInterface::class), $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics($this->newRequest(['s' => $signature, 'fallback' => $target]), null, null);
    }

    public function testAFallbackThatIsNotAWebUrlIsNeverFollowed(): void
    {
        $target = 'javascript:alert(1)';
        $signature = $this->newSigner()->signLink(12, 34, $target);
        $controller = new StatisticsController($this->createStub(EntityManagerInterface::class), $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics($this->newRequest(['s' => $signature, 'fallback' => $target]), null, null);
    }

    public function testASignedUrlWithItsFallbackStillRedirectsToTheStoredLink(): void
    {
        [$recipient, $link] = $this->newRecipientAndLink();
        $target = 'https://example.test/other';
        $signature = $this->newSigner()->signLink(12, 34, $target);
        $controller = new StatisticsController($this->newEntityManager(), $this->newSigner());

        $response = $controller->statistics(
            $this->newRequest(['s' => $signature, 'fallback' => $target]),
            $recipient,
            $link,
        );

        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    /**
     * @param array<string, string> $query
     */
    private function newRequest(array $query): Request
    {
        return new Request($query, [], ['recipient' => '12', 'link' => '34']);
    }

    /**
     * @return array{Recipient, Link}
     */
    private function newRecipientAndLink(): array
    {
        $mail = new Mail();

        return [
            (new Recipient())->setId(12)->setMail($mail),
            (new Link())->setId(34)->setMail($mail)->setUrl(self::PRIVATE_URL),
        ];
    }

    private function newSigner(?string $legacyUntil = null, string $now = '2027-01-01 12:00:00'): TrackingUrlSigner
    {
        return new TrackingUrlSigner(
            new ParameterBag([
                'lle_hermes.app_secret' => 'secret',
                'lle_hermes.tracking_legacy_links_until' => $legacyUntil,
            ]),
            new MockClock($now, date_default_timezone_get()),
        );
    }

    private function newEntityManager(): EntityManagerInterface
    {
        $repository = $this->createStub(LinkOpeningRepository::class);
        $repository->method('findByLinkAndRecipient')->willReturn(null);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return $em;
    }
}
