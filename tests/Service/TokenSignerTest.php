<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Lle\HermesBundle\Service\TokenSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

class TokenSignerTest extends TestCase
{
    public function testATokenIsStableAndShort(): void
    {
        $signer = $this->newSigner();

        $this->assertSame($signer->sign('unsubscribe', 'a@2le.net', ''), $signer->sign('unsubscribe', 'a@2le.net', ''));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $signer->sign('unsubscribe', 'a@2le.net', ''));
    }

    public function testThePurposeAndEveryPartAreSigned(): void
    {
        $signer = $this->newSigner();
        $token = $signer->sign('unsubscribe', 'a@2le.net', 'NEWS');

        $this->assertTrue($signer->isValid($token, '', 'unsubscribe', 'a@2le.net', 'NEWS'));
        $this->assertFalse($signer->isValid($token, '', 'consent', 'a@2le.net', 'NEWS'));
        $this->assertFalse($signer->isValid($token, '', 'unsubscribe', 'b@2le.net', 'NEWS'));
        $this->assertFalse($signer->isValid($token, '', 'unsubscribe', 'a@2le.net', 'OTHER'));
        $this->assertFalse($signer->isValid($token, '', 'unsubscribe', 'a@2le.net'));
    }

    public function testTheBoundaryBetweenPartsIsSigned(): void
    {
        $signer = $this->newSigner();

        $this->assertNotSame(
            $signer->sign('unsubscribe', 'a@2le.net', 'BC'),
            $signer->sign('unsubscribe', 'a@2le.netB', 'C'),
        );
    }

    public function testTheSecretIsPartOfTheToken(): void
    {
        $this->assertNotSame(
            $this->newSigner('secret-a')->sign('consent', 'a@2le.net'),
            $this->newSigner('secret-b')->sign('consent', 'a@2le.net'),
        );
    }

    public function testTheTokenIsNotTheSecretHashedWithTheData(): void
    {
        $token = $this->newSigner()->sign('consent', 'a@2le.net');

        $this->assertNotSame(md5('a@2le.net' . 'secret'), $token);
        $this->assertNotSame(substr(hash_hmac('sha256', "consent\na@2le.net", 'secret'), 0, 32), $token);
    }

    public function testTheOldMd5TokenIsAcceptedWithoutADay(): void
    {
        $token = md5('a@2le.net' . 'secret');

        $this->assertTrue($this->newSigner()->isValid($token, 'a@2le.net', 'consent', 'a@2le.net'));
    }

    public function testTheOldMd5TokenIsAcceptedUntilTheEndOfTheDay(): void
    {
        $token = md5('a@2le.net' . 'secret');

        $this->assertTrue(
            $this->newSigner('secret', '2027-01-31', '2027-01-31 23:00:00')
                ->isValid($token, 'a@2le.net', 'consent', 'a@2le.net'),
        );
        $this->assertFalse(
            $this->newSigner('secret', '2027-01-31', '2027-02-01 00:00:01')
                ->isValid($token, 'a@2le.net', 'consent', 'a@2le.net'),
        );
    }

    private function newSigner(
        string $secret = 'secret',
        ?string $legacyUntil = null,
        string $now = '2027-01-01 12:00:00',
    ): TokenSigner {
        return new TokenSigner(
            new ParameterBag([
                'lle_hermes.app_secret' => $secret,
                'lle_hermes.tokens_legacy_md5_until' => $legacyUntil,
            ]),
            new MockClock($now, date_default_timezone_get()),
        );
    }
}
