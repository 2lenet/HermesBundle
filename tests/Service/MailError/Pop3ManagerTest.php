<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service\MailError;

use Lle\HermesBundle\Service\MailError\Pop3Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Audit S8: the password of the mailbox went through a connection without a verified certificate.
 */
class Pop3ManagerTest extends TestCase
{
    /**
     * @return iterable<string, array{array<int, mixed>, string}>
     */
    public static function mailboxes(): iterable
    {
        yield 'default: ssl, verified' => [[], '{h:995/pop3/ssl}INBOX'];
        yield 'tls' => [['tls'], '{h:995/pop3/tls}INBOX'];
        yield 'ssl, certificate not verified' => [['ssl', false], '{h:995/pop3/ssl/novalidate-cert}INBOX'];
        yield 'none' => [['none'], '{h:995/pop3/notls}INBOX'];
        yield 'unknown value is not clear text with a certificate' => [['plain'], '{h:995/pop3/notls}INBOX'];
    }

    /**
     * @param array<int, mixed> $options
     */
    #[DataProvider('mailboxes')]
    public function testTheMailboxString(array $options, string $expected): void
    {
        $manager = new Pop3Manager('h', '995', 'u', 'p', ...$options);

        $this->assertSame(
            $expected,
            (new \ReflectionMethod($manager, 'getMailBoxInfos'))->invoke($manager),
        );
    }
}
