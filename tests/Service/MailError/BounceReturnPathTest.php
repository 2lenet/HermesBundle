<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service\MailError;

use Lle\HermesBundle\Service\MailError\BounceReturnPath;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Audit S8: anyone can write to the mailbox of the bounces a message that looks like one.
 */
class BounceReturnPathTest extends TestCase
{
    public function testTheAddressIsUntouchedWhenTheSignatureIsOff(): void
    {
        $path = $this->newPath(false);

        $this->assertFalse($path->isEnabled());
        $this->assertSame('bounce@example.test', $path->forRecipient('bounce@example.test', 12));
    }

    public function testTheAddressCarriesTheRecipientAndASignature(): void
    {
        $address = $this->newPath()->forRecipient('bounce@example.test', 12);

        $this->assertMatchesRegularExpression('/^bounce\+r12\.[0-9a-f]{20}@example\.test$/', $address);
    }

    public function testTheSignatureIsFoundInABounce(): void
    {
        $path = $this->newPath();
        $address = $path->forRecipient('bounce@example.test', 12);
        $message = "Delivered-To: $address\r\nSubject: Undelivered Mail Returned to Sender\r\n\r\nBody";

        $this->assertSame(12, $path->findRecipientId($message));
    }

    public function testASignatureMadeForAnotherRecipientIsRefused(): void
    {
        $path = $this->newPath();
        $address = $path->forRecipient('bounce@example.test', 12);
        $forged = str_replace('+r12.', '+r13.', $address);

        $this->assertNull($path->findRecipientId("Delivered-To: $forged"));
    }

    public function testAnotherSecretRefusesTheSignature(): void
    {
        $address = $this->newPath(true, 'one')->forRecipient('bounce@example.test', 12);

        $this->assertNull($this->newPath(true, 'two')->findRecipientId($address));
    }

    public function testTheValidAddressIsFoundAmongOthers(): void
    {
        $path = $this->newPath();
        $good = $path->forRecipient('bounce@example.test', 7);
        $message = "To: bounce+r99.00000000000000000000@example.test\r\nX-Original-To: $good";

        $this->assertSame(7, $path->findRecipientId($message));
    }

    public function testAMessageWithoutSignatureGivesNothing(): void
    {
        $path = $this->newPath();

        $this->assertNull($path->findRecipientId("To: bounce@example.test\r\nOriginal-Recipient: rfc822;a@b.test"));
        $this->assertNull($path->findRecipientId(''));
    }

    public function testNoIdOrNoDomainGivesTheAddressAsItIs(): void
    {
        $path = $this->newPath();

        $this->assertSame('bounce@example.test', $path->forRecipient('bounce@example.test', null));
        $this->assertSame('bounce', $path->forRecipient('bounce', 3));
    }

    private function newPath(bool $enabled = true, string $secret = 'secret'): BounceReturnPath
    {
        return new BounceReturnPath(new ParameterBag([
            'lle_hermes.app_secret' => $secret,
            'lle_hermes.bounce_verp' => $enabled,
        ]));
    }
}
