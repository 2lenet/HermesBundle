<?php

namespace Lle\HermesBundle\Service\MailError;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Entity\EmailError;
use Lle\HermesBundle\Entity\Error;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Exception\ImapLoginException;
use stdClass;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class MailRecoverer
{
    protected readonly string $host;
    protected readonly string $port;
    protected readonly string $user;
    protected readonly string $password;
    protected readonly string $encryption;
    protected readonly bool $validateCertificate;
    protected readonly BounceReturnPath $bounceReturnPath;
    protected readonly string $rejected;
    protected Pop3Manager $mailServerManager;

    /** What is kept of the message in Error::$content: the sender of a bounce is not trusted. */
    public const MAX_CONTENT_LENGTH = 10000;
    public const REJECTED_DELETE = 'delete';
    public const REJECTED_KEEP = 'keep';
    private const OVERVIEW_CHUNK = 200;
    public const MAX_EMAIL_LENGTH = 255;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailAnalyzer $mailAnalyzer,
        ParameterBagInterface $parameters,
        ?BounceReturnPath $bounceReturnPath = null,
    ) {
        /** @var string $host */
        $host = $parameters->get('lle_hermes.bounce_host');
        /** @var int|string $configuredPort */
        $configuredPort = $parameters->get('lle_hermes.bounce_port');
        $port = (string)$configuredPort;
        /** @var string $user */
        $user = $parameters->get('lle_hermes.bounce_user');
        /** @var string $password */
        $password = $parameters->get('lle_hermes.bounce_password');

        $this->host = $host;
        $this->port = $port;
        $this->user = $user;
        $this->password = $password;

        $encryption = $parameters->has('lle_hermes.bounce_encryption')
            ? $parameters->get('lle_hermes.bounce_encryption')
            : Pop3Manager::ENCRYPTION_SSL;
        $this->encryption = is_string($encryption) ? $encryption : Pop3Manager::ENCRYPTION_SSL;
        $this->validateCertificate = !$parameters->has('lle_hermes.bounce_validate_cert')
            || $parameters->get('lle_hermes.bounce_validate_cert') !== false;
        $this->bounceReturnPath = $bounceReturnPath ?? new BounceReturnPath($parameters);
        $this->rejected = $parameters->has('lle_hermes.bounce_rejected')
            && $parameters->get('lle_hermes.bounce_rejected') === self::REJECTED_KEEP
            ? self::REJECTED_KEEP
            : self::REJECTED_DELETE;
    }

    /**
     * Walks the whole mailbox: a message that is not a bounce, or that is refused, does not stand in front of the ones
     * behind it. `$limit` is the number of bounces that are read (the body is downloaded) in one run.
     */
    public function recoverAll(int $limit = 50, string $folder = Pop3Manager::DEFAULT_FOLDER): int
    {
        $this->mailServerManager = new Pop3Manager(
            $this->host,
            $this->port,
            $this->user,
            $this->password,
            $this->encryption,
            $this->validateCertificate,
        );

        if (!$this->mailServerManager->login($folder)) {
            throw new ImapLoginException();
        }

        $nbRecovered = $this->scan($limit);

        $this->mailServerManager->logout();

        return $nbRecovered;
    }

    protected function scan(int $limit): int
    {
        $total = $this->mailServerManager->countMails();
        $nbRecovered = 0;
        $nbRead = 0;
        for ($offset = 0; $offset < $total && $nbRead < $limit; $offset += self::OVERVIEW_CHUNK) {
            foreach ($this->mailServerManager->getMails(self::OVERVIEW_CHUNK, $offset) as $mail) {
                if (!$this->isBounce($mail)) {
                    continue;
                }
                if ($nbRead++ >= $limit) {
                    break 2;
                }

                if ($this->recoverMail($mail)) {
                    $nbRecovered++;
                }
            }
        }

        return $nbRecovered;
    }

    /**
     * The subject of a message that is read: the one of a bounce.
     */
    protected function isBounce(stdClass $mail): bool
    {
        return isset($mail->uid)
            && isset($mail->subject)
            && is_string($mail->subject)
            && $this->mailAnalyzer->isErrorMail($mail->subject);
    }

    protected function recoverMail(stdClass $mail): bool
    {
        if (!$this->isBounce($mail)) {
            return false;
        }

        $mailBody = $this->mailServerManager->getMailContent($mail->uid);
        if (!$mailBody) {
            return false;
        }

        $to = $this->bounceReturnPath->isEnabled()
            ? $this->getSignedToEmail((string)$this->mailServerManager->getMailHeader($mail->uid), $mailBody)
            : $this->getToEmail($mailBody);
        if (!$to) {
            // With the signature (bounce_verp): it looks like a bounce but names nobody that Hermes sent to (not
            // signed), a forged one or one of a mail sent before the signature. Left in the mailbox, a number of them
            // would stand in front of the real ones (the mailbox is read in full, but never emptied). Without the
            // signature a message that cannot be read is never deleted: it may be a real bounce in a format unknown.
            if ($this->rejected === self::REJECTED_DELETE && $this->bounceReturnPath->isEnabled()) {
                $this->mailServerManager->deleteMail($mail->uid);
            }

            return false;
        }

        $this->saveError($to, $mail->subject, $mailBody);

        $this->mailServerManager->deleteMail($mail->uid);

        return true;
    }

    protected function saveError(string $to, string $subject, ?string $mailBody = null): void
    {
        $emailError = $this->em->getRepository(EmailError::class)->findOneBy(['email' => $to]);

        if (!$emailError) {
            $emailError = new EmailError();
            $emailError->setEmail($to);
        }

        $emailError->incrementNbError();
        $this->em->persist($emailError);

        $error = new Error();
        $error->setDate(new DateTime())
            ->setSubject(mb_substr($subject, 0, 255))
            ->setContent($mailBody === null ? null : substr($mailBody, 0, self::MAX_CONTENT_LENGTH))
            ->setEmailError($emailError);
        $this->em->persist($error);

        $this->em->flush();
    }

    /**
     * The address of the recipient named by the signed return path of the bounce, not the one it claims.
     */
    protected function getSignedToEmail(string $header, string $mailBody): ?string
    {
        $recipientId = $this->bounceReturnPath->findRecipientId($header . "\n" . $mailBody);
        if ($recipientId === null) {
            return null;
        }

        $recipient = $this->em->getRepository(Recipient::class)->find($recipientId);

        return $this->cleanEmail((string)$recipient?->getToEmail());
    }

    /**
     * The `Original-Recipient` (or else `Final-Recipient`) that the message claims: only a valid address of a
     * sensible length is kept.
     */
    protected function getToEmail(string $mailBody): ?string
    {
        // Final-Recipient is the one that RFC 3464 requires: Original-Recipient is optional, and many servers only
        // send the first. The original one is read before the final one.
        foreach (['Original', 'Final'] as $kind) {
            $pattern = '/^' . $kind . '-Recipient:[ \t]*(?:rfc822[ \t]*;)?[ \t]*(.+?)[ \t]*\r?$/mi';
            if (preg_match($pattern, $mailBody, $match)) {
                return $this->cleanEmail($match[1]);
            }
        }

        return null;
    }

    protected function cleanEmail(string $email): ?string
    {
        $email = trim($email, " \t\n\r\0\x0B<>");
        if ($email === '' || strlen($email) > self::MAX_EMAIL_LENGTH) {
            return null;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) ?: null;
    }
}
