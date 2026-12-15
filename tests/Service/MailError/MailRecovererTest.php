<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service\MailError;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\HermesBundle\Entity\EmailError;
use Lle\HermesBundle\Entity\Error;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Service\MailError\BounceReturnPath;
use Lle\HermesBundle\Service\MailError\MailAnalyzer;
use Lle\HermesBundle\Service\MailError\MailRecoverer;
use Lle\HermesBundle\Service\MailError\Pop3Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Audit S8, Q4: the bounces come from outside.
 */
class MailRecovererTest extends TestCase
{
    /** @var list<object> */
    private array $persisted = [];

    public function testAClaimedRecipientIsCleanedAndValidated(): void
    {
        $body = 'Original-Recipient: rfc822; <Bob@Example.test> ' . "\r\n";
        $recoverer = $this->newRecoverer(false, $this->server($body));

        $this->assertTrue($this->recover($recoverer));
        $this->assertSame('Bob@Example.test', $this->emailError()->getEmail());
    }

    public function testAnAddressThatIsNotOneIsRefused(): void
    {
        foreach (['not an address', 'a@b', str_repeat('a', 250) . '@example.test', ''] as $claimed) {
            $this->persisted = [];
            $recoverer = $this->newRecoverer(false, $this->server("Original-Recipient: rfc822;$claimed\r\n"));

            $this->assertFalse($this->recover($recoverer), $claimed);
            $this->assertSame([], $this->persisted);
        }
    }

    public function testAMessageWithoutRecipientIsRefused(): void
    {
        $recoverer = $this->newRecoverer(false, $this->server("Status: 5.1.1\r\n"));

        $this->assertFalse($this->recover($recoverer));
    }

    public function testTheFinalRecipientIsUsedWhenThereIsNoOriginalOne(): void
    {
        $recoverer = $this->newRecoverer(false, $this->server("Final-Recipient: rfc822;a@example.test\r\n"));

        $this->assertTrue($this->recover($recoverer));
        $this->assertSame('a@example.test', $this->emailError()->getEmail());
    }

    public function testAMessageThatCannotBeReadIsNeverDeletedWithoutTheSignature(): void
    {
        $server = $this->server("Status: 5.1.1\r\n");
        $server->expects($this->never())->method('deleteMail');

        $this->assertFalse($this->recover($this->newRecoverer(false, $server)));
    }

    public function testTheBodyIsTruncated(): void
    {
        $body = "Original-Recipient: rfc822;a@example.test\r\n" . str_repeat('x', 50000);
        $recoverer = $this->newRecoverer(false, $this->server($body));

        $this->assertTrue($this->recover($recoverer, '550 ' . str_repeat('s', 400)));
        $error = $this->error();
        $this->assertSame(MailRecoverer::MAX_CONTENT_LENGTH, strlen((string)$error->getContent()));
        $this->assertSame(255, strlen((string)$error->getSubject()));
    }

    public function testAMessageWithoutSubjectDoesNotRaiseANotice(): void
    {
        $recoverer = $this->newRecoverer(false, $this->server(''));

        $this->assertFalse($this->callRecover($recoverer, (object)['uid' => 1]));
    }

    public function testASignedBounceBlocksTheRecipientItNames(): void
    {
        $path = $this->path();
        $signed = $path->forRecipient('bounce@example.test', 5);
        $server = $this->server("Original-Recipient: rfc822;victim@example.test\r\n", "To: $signed\r\n");
        $recoverer = $this->newRecoverer(true, $server, [5 => 'client@example.test']);

        $this->assertTrue($this->recover($recoverer));
        $this->assertSame('client@example.test', $this->emailError()->getEmail());
    }

    public function testABounceWithoutSignatureIsIgnoredWhenTheSignatureIsOn(): void
    {
        $server = $this->server("Original-Recipient: rfc822;victim@example.test\r\n", "To: bounce@example.test\r\n");
        $server->expects($this->once())->method('deleteMail')->with(1);
        $recoverer = $this->newRecoverer(true, $server, [5 => 'client@example.test']);

        $this->assertFalse($this->recover($recoverer));
        $this->assertSame([], $this->persisted);
    }

    public function testASignedBounceOfAnUnknownRecipientIsIgnored(): void
    {
        $signed = $this->path()->forRecipient('bounce@example.test', 99);
        $recoverer = $this->newRecoverer(true, $this->server('x', "To: $signed\r\n"), []);

        $this->assertFalse($this->recover($recoverer));
    }

    public function testARefusedBounceIsKeptWhenTheConfigurationSaysSo(): void
    {
        $server = $this->server("Original-Recipient: rfc822;victim@example.test\r\n", "To: bounce@example.test\r\n");
        $server->expects($this->never())->method('deleteMail');
        $recoverer = $this->newRecoverer(true, $server, [], 'keep');

        $this->assertFalse($this->recover($recoverer));
    }

    public function testRefusedMessagesDoNotStandInFrontOfTheRealBounces(): void
    {
        $signed = $this->path()->forRecipient('bounce@example.test', 5);
        $server = $this->server('x', "To: $signed\r\n");
        $server->method('countMails')->willReturn(450);
        $server->method('getMails')->willReturnCallback(static function (int $limit, int $offset): array {
            $messages = [];
            for ($i = $offset + 1; $i <= min($offset + $limit, 450); $i++) {
                $messages[] = (object)['uid' => $i, 'subject' => $i <= 300 ? 'Hello' : '550 User unknown'];
            }

            return $messages;
        });
        $recoverer = $this->newRecoverer(true, $server, [5 => 'client@example.test']);

        $this->assertSame(50, (new \ReflectionMethod(MailRecoverer::class, 'scan'))->invoke($recoverer, 50));
    }

    private function path(): BounceReturnPath
    {
        return new BounceReturnPath($this->bag(true));
    }

    private function bag(bool $verp): ParameterBag
    {
        return new ParameterBag([
            'lle_hermes.app_secret' => 'secret',
            'lle_hermes.bounce_verp' => $verp,
            'lle_hermes.bounce_host' => 'h',
            'lle_hermes.bounce_port' => '995',
            'lle_hermes.bounce_user' => 'bounce@example.test',
            'lle_hermes.bounce_password' => 'p',
        ]);
    }

    private function server(string $body, string $header = ''): Pop3Manager&\PHPUnit\Framework\MockObject\MockObject
    {
        $server = $this->createMock(Pop3Manager::class);
        $server->method('getMailContent')->willReturn($body);
        $server->method('getMailHeader')->willReturn($header);

        return $server;
    }

    /**
     * @param array<int, string> $recipients
     */
    private function newRecoverer(
        bool $verp,
        Pop3Manager $server,
        array $recipients = [],
        string $rejected = 'delete',
    ): MailRecoverer {
        $recipientRepository = $this->createStub(EntityRepository::class);
        $recipientRepository->method('find')->willReturnCallback(
            static fn (int $id): ?Recipient => isset($recipients[$id])
                ? (new Recipient())->setToEmail($recipients[$id])
                : null,
        );
        $emailErrorRepository = $this->createStub(EntityRepository::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => $class === Recipient::class
                ? $recipientRepository
                : $emailErrorRepository,
        );
        $em->method('persist')->willReturnCallback(function (object $object): void {
            $this->persisted[] = $object;
        });

        $bag = $this->bag($verp);
        $bag->set('lle_hermes.bounce_rejected', $rejected);
        $recoverer = new MailRecoverer($em, new MailAnalyzer(), $bag, new BounceReturnPath($bag));
        (new \ReflectionProperty(MailRecoverer::class, 'mailServerManager'))->setValue($recoverer, $server);

        return $recoverer;
    }

    private function recover(MailRecoverer $recoverer, string $subject = '550 User unknown'): bool
    {
        return $this->callRecover($recoverer, (object)['uid' => 1, 'subject' => $subject]);
    }

    private function callRecover(MailRecoverer $recoverer, \stdClass $mail): bool
    {
        return (new \ReflectionMethod(MailRecoverer::class, 'recoverMail'))->invoke($recoverer, $mail);
    }

    private function emailError(): EmailError
    {
        foreach ($this->persisted as $object) {
            if ($object instanceof EmailError) {
                return $object;
            }
        }
        $this->fail('No EmailError saved.');
    }

    private function error(): Error
    {
        foreach ($this->persisted as $object) {
            if ($object instanceof Error) {
                return $object;
            }
        }
        $this->fail('No Error saved.');
    }
}
