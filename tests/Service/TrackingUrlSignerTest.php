<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Lle\HermesBundle\Service\TrackingUrlSigner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

class TrackingUrlSignerTest extends TestCase
{
    public function testALinkSignatureIsStableAndShort(): void
    {
        $signer = $this->newSigner();

        $this->assertSame($signer->signLink(12, 34), $signer->signLink(12, 34));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $signer->signLink(12, 34));
    }

    public function testASignatureOnlyValidatesItsOwnIds(): void
    {
        $signer = $this->newSigner();
        $signature = $signer->signLink(12, 34);

        $this->assertTrue($signer->isLinkSignatureValid(12, 34, $signature));
        $this->assertFalse($signer->isLinkSignatureValid(13, 34, $signature));
        $this->assertFalse($signer->isLinkSignatureValid(12, 35, $signature));
        $this->assertFalse($signer->isLinkSignatureValid(34, 12, $signature));
        $this->assertFalse($signer->isLinkSignatureValid(12, 34, ''));
    }

    public function testTheFallbackIsPartOfTheSignature(): void
    {
        $signer = $this->newSigner();
        $signature = $signer->signLink(12, 34, 'https://example.test/a');

        $this->assertTrue($signer->isLinkSignatureValid(12, 34, $signature, 'https://example.test/a'));
        $this->assertFalse($signer->isLinkSignatureValid(12, 34, $signature, 'https://example.test/b'));
        $this->assertFalse($signer->isLinkSignatureValid(12, 34, $signature));
    }

    public function testTheSecretIsPartOfTheSignature(): void
    {
        $this->assertNotSame(
            $this->newSigner('secret-a')->signLink(12, 34),
            $this->newSigner('secret-b')->signLink(12, 34),
        );
    }

    public function testTheOpeningSignatureCannotBeUsedForALink(): void
    {
        $signer = $this->newSigner();

        $this->assertTrue($signer->isOpeningSignatureValid(12, $signer->signOpening(12)));
        $this->assertFalse($signer->isOpeningSignatureValid(12, $signer->signLink(12, 0)));
        $this->assertFalse($signer->isLinkSignatureValid(12, 0, $signer->signOpening(12)));
    }

    public function testUnsignedUrlsAreAcceptedWithoutADay(): void
    {
        $this->assertTrue($this->newSigner()->acceptsUnsignedUrls());
    }

    public function testUnsignedUrlsAreAcceptedUntilTheEndOfTheDay(): void
    {
        $this->assertTrue($this->newSigner('secret', '2027-01-31', '2027-01-31 23:00:00')->acceptsUnsignedUrls());
        $this->assertFalse($this->newSigner('secret', '2027-01-31', '2027-02-01 00:00:01')->acceptsUnsignedUrls());
    }

    public function testAnUnsignedUrlThatIsAcceptedIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $signer = new TrackingUrlSigner(
            new ParameterBag(['lle_hermes.app_secret' => 'secret']),
            new MockClock('2027-01-01 12:00:00', date_default_timezone_get()),
            $logger,
        );

        $this->assertTrue($signer->acceptsUnsignedUrls());
    }

    public function testAnUnsignedUrlThatIsRefusedIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $signer = new TrackingUrlSigner(
            new ParameterBag([
                'lle_hermes.app_secret' => 'secret',
                'lle_hermes.tracking_legacy_links_until' => '2026-12-31',
            ]),
            new MockClock('2027-01-01 12:00:00', date_default_timezone_get()),
            $logger,
        );

        $this->assertFalse($signer->acceptsUnsignedUrls());
    }

    private function newSigner(
        string $secret = 'secret',
        ?string $legacyUntil = null,
        string $now = '2027-01-01 12:00:00',
    ): TrackingUrlSigner {
        return new TrackingUrlSigner(
            new ParameterBag([
                'lle_hermes.app_secret' => $secret,
                'lle_hermes.tracking_legacy_links_until' => $legacyUntil,
            ]),
            new MockClock($now, date_default_timezone_get()),
        );
    }
}
