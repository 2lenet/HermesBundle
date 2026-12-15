<?php

namespace Lle\HermesBundle\Service\MailError;

use IMAP\Connection;

class Pop3Manager
{
    public const DEFAULT_FOLDER = 'INBOX';
    public const ENCRYPTION_SSL = 'ssl';
    public const ENCRYPTION_TLS = 'tls';
    public const ENCRYPTION_NONE = 'none';

    protected Connection $imap;

    public function __construct(
        protected readonly string $host,
        protected readonly string $port,
        protected readonly string $user,
        protected readonly string $password,
        protected readonly string $encryption = self::ENCRYPTION_SSL,
        protected readonly bool $validateCertificate = true,
    ) {
    }

    public function login(string $folder = self::DEFAULT_FOLDER): bool
    {
        try {
            $mailbox = $this->getMailBoxInfos($folder);
            $imap = imap_open($mailbox, $this->user, $this->password);
        } catch (\ErrorException $exception) {
            return false;
        }

        if (!$imap) {
            return false;
        }

        $this->imap = $imap;

        return true;
    }

    public function logout(): bool
    {
        return imap_close($this->imap, CL_EXPUNGE);
    }

    public function countMails(): int
    {
        return (int)imap_num_msg($this->imap);
    }

    /**
     * The overview of `$limit` messages, from the one after the `$offset` first ones (the numbers of the messages
     * do not change during the session: what is deleted goes away when it ends).
     *
     * @return array<int, \stdClass>
     */
    public function getMails(int $limit, int $offset = 0): array
    {
        $last = min($offset + $limit, $this->countMails());
        if ($last <= $offset) {
            return [];
        }
        $sequence = ($offset + 1) . ':' . $last;

        $mails = imap_fetch_overview($this->imap, $sequence);
        if (!$mails) {
            return [];
        }

        return $mails;
    }

    public function getMailHeader(int $uid): ?string
    {
        $header = imap_fetchheader($this->imap, $uid, FT_UID);

        return $header ?: null;
    }

    public function getMailContent(int $uid): ?string
    {
        $body = imap_body($this->imap, $uid, FT_UID);
        if (!$body) {
            return null;
        }

        return $body;
    }

    public function deleteMail(int $uid): bool
    {
        return imap_delete($this->imap, (string)$uid, FT_UID);
    }

    /**
     * The password of the mailbox goes through an encrypted connection whose certificate is verified, unless the
     * configuration says otherwise (`bounce_encryption`, `bounce_validate_cert`).
     */
    protected function getMailBoxInfos(string $folder = self::DEFAULT_FOLDER): string
    {
        $flags = match ($this->encryption) {
            self::ENCRYPTION_SSL => '/ssl',
            self::ENCRYPTION_TLS => '/tls',
            default => '/notls',
        };
        $flags .= $this->validateCertificate || $this->encryption === self::ENCRYPTION_NONE
            ? ''
            : '/novalidate-cert';

        return '{' . $this->host . ':' . $this->port . '/pop3' . $flags . '}' . $folder;
    }
}
