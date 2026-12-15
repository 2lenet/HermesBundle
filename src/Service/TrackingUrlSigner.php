<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Signs the public tracking URLs of the mails (opening pixel, link redirection).
 *
 * The recipient and the link are database ids: without a signature, anyone can walk through them and read the target
 * URL of every link, personalised ones included (check-in, offer, password reset...). The signature is a HMAC of the
 * ids, made with `lle_hermes.app_secret`, so that only the URLs written in the mails are valid.
 *
 * The links of the mails sent before the signature exist have none: they are accepted until the day given in
 * `lle_hermes.tracking.legacy_links_until` (always, without it).
 */
class TrackingUrlSigner
{
    /** Query parameter that carries the signature. */
    public const PARAMETER = 's';

    private const PURPOSE_LINK = 'link';
    private const PURPOSE_OPEN = 'open';
    private const LENGTH = 32;

    protected readonly string $secret;
    protected readonly ?\DateTimeImmutable $legacyLinksEnd;

    public function __construct(
        ParameterBagInterface $parameters,
        protected readonly ?ClockInterface $clock = null,
        protected readonly ?LoggerInterface $logger = null,
    ) {
        /** @var string $secret */
        $secret = $parameters->get('lle_hermes.app_secret');
        // a key of its own: a signature seen in a URL gives nothing about the secret, nor about the other tokens
        $this->secret = hash_hmac('sha256', 'lle_hermes.tracking', $secret);

        $until = $parameters->has('lle_hermes.tracking_legacy_links_until')
            ? $parameters->get('lle_hermes.tracking_legacy_links_until')
            : null;
        $this->legacyLinksEnd = is_string($until) && $until !== ''
            ? new \DateTimeImmutable($until . ' 23:59:59')
            : null;
    }

    /**
     * @param string $fallback URL written in the `fallback` parameter, signed with the ids: it is only followed when
     *                         the link of the recipient no longer exists, and only if it is the one written in the
     *                         mail.
     */
    public function signLink(int $recipientId, int $linkId, string $fallback = ''): string
    {
        return $this->sign(self::PURPOSE_LINK, [$recipientId, $linkId], $fallback);
    }

    public function signOpening(int $recipientId): string
    {
        return $this->sign(self::PURPOSE_OPEN, [$recipientId]);
    }

    public function isLinkSignatureValid(
        int $recipientId,
        int $linkId,
        string $signature,
        string $fallback = '',
    ): bool {
        return hash_equals($this->signLink($recipientId, $linkId, $fallback), $signature);
    }

    public function isOpeningSignatureValid(int $recipientId, string $signature): bool
    {
        return hash_equals($this->signOpening($recipientId), $signature);
    }

    /**
     * Whether a URL without signature (sent before the signature existed) is still accepted.
     */
    public function acceptsUnsignedUrls(): bool
    {
        if ($this->legacyLinksEnd === null) {
            return true;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return $now <= $this->legacyLinksEnd;
    }

    /**
     * To be called when a URL without signature has been accepted: so that a project sees how many of these URLs are
     * still used, and can set the day (lle_hermes.tracking.legacy_links_until) from which they are refused.
     */
    public function reportUnsignedUrl(): void
    {
        $this->logger?->info(
            'Hermes: a tracking URL without signature was accepted (lle_hermes.tracking.legacy_links_until).',
        );
    }

    /**
     * @param array<int> $ids
     */
    private function sign(string $purpose, array $ids, string $extra = ''): string
    {
        $data = 'tracking|' . $purpose . '|' . implode('|', $ids) . '|' . hash('sha256', $extra);

        return substr(hash_hmac('sha256', $data, $this->secret), 0, self::LENGTH);
    }
}
