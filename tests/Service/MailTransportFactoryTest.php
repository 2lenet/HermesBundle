<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Lle\HermesBundle\Exception\InvalidTransportException;
use Lle\HermesBundle\Service\MailTransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Audit S9: the DSN of a mail is stored in the database and is given to Transport::fromDsn() as it is, whatever its
 * scheme (`sendmail://default?command=...`).
 */
class MailTransportFactoryTest extends TestCase
{
    public function testSmtpAndSmtpsAreAcceptedByDefault(): void
    {
        $factory = $this->newFactory();

        $dsn = 'smtp://user:pass@mail.example.test:25';

        $this->assertSame($dsn, $factory->resolve($dsn));
        $this->assertSame('SMTPS://mail.example.test', $factory->resolve('SMTPS://mail.example.test'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedDsns(): iterable
    {
        yield 'sendmail runs a command' => ['sendmail://default?command=/bin/touch%20/tmp/pwned'];
        yield 'native' => ['native://default'];
        yield 'null' => ['null://null'];
        yield 'failover' => ['failover(smtp://a smtp://b)'];
        yield 'no scheme' => ['mail.example.test'];
        yield 'empty' => [''];
        yield 'a path' => ['/etc/passwd'];
        yield 'smtp in the query' => ['sendmail://default?x=smtp://a'];
    }

    #[DataProvider('refusedDsns')]
    public function testAnotherSchemeIsRefused(string $dsn): void
    {
        $this->expectException(InvalidTransportException::class);

        $this->newFactory()->getMailer($dsn);
    }

    public function testTheSchemesAreConfigurable(): void
    {
        $factory = $this->newFactory(['lle_hermes.dsn_schemes' => ['smtp', 'ses+smtp']]);

        $this->assertSame('ses+smtp://k:s@default', $factory->resolve('ses+smtp://k:s@default'));
        $this->expectException(InvalidTransportException::class);

        $factory->resolve('smtps://mail.example.test');
    }

    public function testAReferenceGivesTheDsnOfTheConfiguration(): void
    {
        $dsn = 'smtp://user:secret@news.example.test';
        $factory = $this->newFactory(['lle_hermes.transports' => ['marketing' => $dsn]]);

        $this->assertSame($dsn, $factory->resolve('@marketing'));
        $this->assertSame($factory->getMailer('@marketing'), $factory->getMailer('@marketing'));
    }

    public function testAReferenceToAnUnknownTransportIsRefused(): void
    {
        $this->expectException(InvalidTransportException::class);
        $this->expectExceptionMessage('"unknown" is not configured');

        $this->newFactory()->getMailer('@unknown');
    }

    public function testAMailerIsKeptForItsDsn(): void
    {
        $factory = $this->newFactory();

        $this->assertSame(
            $factory->getMailer('smtp://u:p@mail.example.test:25'),
            $factory->getMailer('smtp://u:p@mail.example.test:25'),
        );
        $this->assertNotSame(
            $factory->getMailer('smtp://u:p@mail.example.test:25'),
            $factory->getMailer('smtp://u:p@other.example.test:25'),
        );
    }

    public function testTheErrorNeverRepeatsTheDsn(): void
    {
        $factory = $this->newFactory(['lle_hermes.transports' => ['broken' => 'nope://user:secret@host']]);

        try {
            $factory->getMailer('@broken');
            $this->fail('The transport cannot be created.');
        } catch (InvalidTransportException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertStringNotContainsString('user', $e->getMessage());
        }
    }

    public function testTheSchemeOfARefusedDsnIsNamedWithoutItsPassword(): void
    {
        try {
            $this->newFactory()->getMailer('sendmail://user:secret@default');
            $this->fail('The scheme is refused.');
        } catch (InvalidTransportException $e) {
            $this->assertStringContainsString('"sendmail"', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function newFactory(array $parameters = []): MailTransportFactory
    {
        return new MailTransportFactory(new ParameterBag($parameters));
    }
}
