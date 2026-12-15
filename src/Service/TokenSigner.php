<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Signs the tokens of the public links of the mails (unsubscription, consent).
 *
 * The token is a HMAC-SHA256 of what it protects, truncated to 32 hexadecimal characters, made with a key derived from
 * `lle_hermes.app_secret` for Hermes only: a token seen in a mail gives nothing about the secret that the rest of the
 * application uses (CSRF, remember me...), and a token made for one purpose is not valid for another.
 *
 * The links of the mails sent before it exist carry `md5(data . secret)`. They have to keep working (an unsubscription
 * link must not die), so they are accepted until the day given in `lle_hermes.tokens.legacy_md5_until` (always,
 * without it).
 */
class TokenSigner
{
    private const int LENGTH = 32;

    protected readonly string $secret;
    protected readonly string $key;
    protected readonly ?\DateTimeImmutable $legacyEnd;

    public function __construct(
        ParameterBagInterface $parameters,
        protected readonly ?ClockInterface $clock = null,
        protected readonly ?LoggerInterface $logger = null,
    ) {
        /** @var string $secret */
        $secret = $parameters->get('lle_hermes.app_secret');
        $this->secret = $secret;
        $this->key = hash_hmac('sha256', 'lle_hermes.token', $secret);

        $until = $parameters->has('lle_hermes.tokens_legacy_md5_until')
            ? $parameters->get('lle_hermes.tokens_legacy_md5_until')
            : null;
        $this->legacyEnd = is_string($until) && $until !== ''
            ? new \DateTimeImmutable($until . ' 23:59:59')
            : null;
    }

    public function sign(string $purpose, string ...$parts): string
    {
        return substr(hash_hmac('sha256', $purpose . "\n" . implode("\n", $parts), $this->key), 0, self::LENGTH);
    }

    /**
     * @param string $legacyData what the token of the old links was made of, before the secret
     */
    public function isValid(string $token, string $legacyData, string $purpose, string ...$parts): bool
    {
        if (hash_equals($this->sign($purpose, ...$parts), $token)) {
            return true;
        }

        $legacy = $this->acceptsLegacy() && hash_equals(md5($legacyData . $this->secret), $token);
        if ($legacy) {
            // so that a project sees when these links are no longer used (lle_hermes.tokens.legacy_md5_until)
            $this->logger?->warning(
                'Hermes: a link with an md5 token is accepted (lle_hermes.tokens.legacy_md5_until).',
            );
        }

        return $legacy;
    }

    public function acceptsLegacy(): bool
    {
        if ($this->legacyEnd === null) {
            return true;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return $now <= $this->legacyEnd;
    }
}
