<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Service;

use Lle\HermesBundle\Exception\InvalidTransportException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;

/**
 * Mailers of the mails that have a transport of their own (`Mail::getDsn()`).
 *
 * The value stored on the mail is either a DSN, which holds the password of the SMTP account in the database and is
 * only accepted with a scheme of `lle_hermes.dsn_schemes` (`sendmail://default?command=...` runs a command), or the
 * reference `@name` of a transport of `lle_hermes.transports`, whose DSN stays in the configuration (an environment
 * variable) and never reaches the database. Prefer the reference.
 *
 * A mailer is kept for the DSN it was made for: a mail sent to a thousand recipients does not open a thousand
 * connections.
 */
class MailTransportFactory
{
    public const REFERENCE_PREFIX = '@';

    /** @var array<string, MailerInterface> */
    private array $mailers = [];

    /** @var array<string, string> */
    private readonly array $transports;

    /** @var string[] */
    private readonly array $schemes;

    public function __construct(ParameterBagInterface $parameters)
    {
        /** @var array<string, string> $transports */
        $transports = $parameters->has('lle_hermes.transports') ? $parameters->get('lle_hermes.transports') : [];
        $this->transports = $transports;

        /** @var string[] $schemes */
        $schemes = $parameters->has('lle_hermes.dsn_schemes') ? $parameters->get('lle_hermes.dsn_schemes') : [];
        $this->schemes = array_map('strtolower', $schemes ?: ['smtp', 'smtps']);
    }

    /**
     * @throws InvalidTransportException
     */
    public function getMailer(string $dsnOrReference): MailerInterface
    {
        $dsn = $this->resolve($dsnOrReference);

        if (!isset($this->mailers[$dsn])) {
            try {
                $this->mailers[$dsn] = new SymfonyMailer(Transport::fromDsn($dsn));
            } catch (\Throwable $e) {
                // the message of Symfony can repeat the DSN
                throw new InvalidTransportException('The mail transport cannot be created: ' . $e::class . '.');
            }
        }

        return $this->mailers[$dsn];
    }

    /**
     * @throws InvalidTransportException
     */
    public function resolve(string $dsnOrReference): string
    {
        if (str_starts_with($dsnOrReference, self::REFERENCE_PREFIX)) {
            $name = substr($dsnOrReference, strlen(self::REFERENCE_PREFIX));
            if (!isset($this->transports[$name])) {
                throw new InvalidTransportException(sprintf('The mail transport "%s" is not configured.', $name));
            }

            // the DSN of the configuration is the project's: any scheme
            return $this->transports[$name];
        }

        if (!preg_match('#^([a-z][a-z0-9+.-]*)://#i', $dsnOrReference, $matches)) {
            throw new InvalidTransportException('The DSN of the mail is not a DSN.');
        }
        if (!in_array(strtolower($matches[1]), $this->schemes, true)) {
            throw new InvalidTransportException(sprintf(
                'The scheme "%s" is not allowed for the DSN of a mail (lle_hermes.dsn_schemes).',
                $matches[1],
            ));
        }

        return $dsnOrReference;
    }
}
