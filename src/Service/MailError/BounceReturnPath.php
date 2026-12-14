<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Service\MailError;

use Lle\HermesBundle\Service\TokenSigner;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Signs the return path of the mails (VERP): `bounce+r<recipient id>.<signature>@domain`.
 *
 * The mailbox of the bounces is a public address: anyone can write to it a message that looks like a bounce, with the
 * `Original-Recipient` of their choice, to have an address blocked (the recipients in error are no longer mailed).
 * With `lle_hermes.bounce_verp`, a bounce is only accepted when it carries an address that Hermes signed, and the
 * address that is blocked is the one of the recipient that the signature names, never the one the message claims.
 *
 * Needs a mailbox that accepts the `+tag` of the addresses (sub-addressing).
 */
class BounceReturnPath
{
    private const PURPOSE = 'bounce';
    private const LENGTH = 20;
    private const PATTERN = '/\+r(\d{1,10})\.([0-9a-f]{20})@/i';

    protected readonly TokenSigner $tokenSigner;
    protected readonly bool $enabled;

    public function __construct(ParameterBagInterface $parameters, ?TokenSigner $tokenSigner = null)
    {
        $this->tokenSigner = $tokenSigner ?? new TokenSigner($parameters);
        $this->enabled = $parameters->has('lle_hermes.bounce_verp')
            && $parameters->get('lle_hermes.bounce_verp') === true;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The address itself when the signature is off, or when it has no domain to add a tag to.
     */
    public function forRecipient(string $address, ?int $recipientId): string
    {
        $at = strrpos($address, '@');
        if (!$this->enabled || $recipientId === null || $recipientId < 1 || $at === false || $at === 0) {
            return $address;
        }

        return substr($address, 0, $at) . '+r' . $recipientId . '.' . $this->sign($recipientId) . substr($address, $at);
    }

    /**
     * The id of the recipient named by the first valid signed address found in the message.
     */
    public function findRecipientId(string $message): ?int
    {
        if (!preg_match_all(self::PATTERN, $message, $matches, PREG_SET_ORDER)) {
            return null;
        }

        foreach ($matches as $match) {
            $id = (int)$match[1];
            if ($id > 0 && hash_equals($this->sign($id), strtolower($match[2]))) {
                return $id;
            }
        }

        return null;
    }

    private function sign(int $recipientId): string
    {
        return substr($this->tokenSigner->sign(self::PURPOSE, (string)$recipientId), 0, self::LENGTH);
    }
}
