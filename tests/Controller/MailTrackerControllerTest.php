<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller;

use Lle\HermesBundle\Controller\MailTrackerController;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Service\MailTracker;
use Lle\HermesBundle\Service\TrackingUrlSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Audit S12: the opening pixel only counts when its URL comes from a mail.
 */
class MailTrackerControllerTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/hermes-pixel-' . bin2hex(random_bytes(6));
        $directory = $this->projectDir . '/vendor/2lenet/hermes-bundle/assets/img';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/pixel.png', 'png');
    }

    protected function tearDown(): void
    {
        $directory = $this->projectDir . '/vendor/2lenet/hermes-bundle/assets/img';
        @unlink($directory . '/pixel.png');
        $paths = [
            '/vendor/2lenet/hermes-bundle/assets/img',
            '/vendor/2lenet/hermes-bundle/assets',
            '/vendor/2lenet/hermes-bundle',
            '/vendor/2lenet',
            '/vendor',
            '',
        ];
        foreach ($paths as $path) {
            @rmdir($this->projectDir . $path);
        }
    }

    public function testASignedUrlCountsTheOpening(): void
    {
        $recipient = (new Recipient())->setId(12);
        $tracker = $this->createMock(MailTracker::class);
        $tracker->expects($this->once())->method('updateTotalOpened')->with($recipient);
        $controller = $this->newController($tracker, $this->newSigner());

        $response = $controller->mailOpened(
            new Request(['s' => $this->newSigner()->signOpening(12)]),
            $recipient,
        );

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testASignatureOfAnotherRecipientCountsNothing(): void
    {
        $tracker = $this->createMock(MailTracker::class);
        $tracker->expects($this->never())->method('updateTotalOpened');
        $controller = $this->newController($tracker, $this->newSigner());

        $this->expectException(NotFoundHttpException::class);

        $controller->mailOpened(
            new Request(['s' => $this->newSigner()->signOpening(13)]),
            (new Recipient())->setId(12),
        );
    }

    public function testAnUnsignedUrlCountsUntilTheLegacyDayOnly(): void
    {
        $recipient = (new Recipient())->setId(12);
        $tracker = $this->createMock(MailTracker::class);
        $tracker->expects($this->once())->method('updateTotalOpened');

        $this->newController($tracker, $this->newSigner('2027-01-31', '2027-01-31 08:00:00'))
            ->mailOpened(new Request(), $recipient);

        $refused = $this->createMock(MailTracker::class);
        $refused->expects($this->never())->method('updateTotalOpened');
        $this->expectException(NotFoundHttpException::class);

        $this->newController($refused, $this->newSigner('2027-01-31', '2027-02-01 08:00:00'))
            ->mailOpened(new Request(), $recipient);
    }

    private function newController(MailTracker $tracker, TrackingUrlSigner $signer): MailTrackerController
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($this->projectDir);

        return new MailTrackerController($kernel, $tracker, $signer);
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
}
