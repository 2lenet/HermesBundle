<?php

namespace Lle\HermesBundle\Service;

use DateInterval;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Exception\NoMailFoundException;
use Lle\HermesBundle\Repository\EmailErrorRepository;
use Lle\HermesBundle\Repository\RecipientRepository;
use Lle\HermesBundle\Repository\UnsubscribeEmailRepository;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Twig\Error\Error as TwigError;

/**
 * Class Sender
 * @package Lle\HermesBundle\Service
 *
 * @author 2LE <2le@2le.net>
 */
class Sender
{
    public const TEMPLATE_ERROR_PREFIX = 'Template error: ';

    protected readonly MailTransportFactory $transportFactory;

    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly EmailErrorRepository $emailErrorRepository,
        protected readonly MailerInterface $mailer,
        protected readonly MailBuilder $mailBuilder,
        protected readonly ParameterBagInterface $parameters,
        protected readonly RecipientRepository $recipientRepository,
        protected readonly UnsubscribeEmailRepository $unsubscribeEmailRepository,
        protected readonly ErrorLogger $errorLogger,
        ?MailTransportFactory $transportFactory = null,
    ) {
        $this->transportFactory = $transportFactory ?? new MailTransportFactory($parameters);
    }

    public function sendAllMails(int $limit = 10): int
    {
        $recipients = $this->recipientRepository->findRecipientsSending(
            Recipient::STATUS_SENDING,
            Mail::STATUS_SENDING,
            $limit
        );

        return $this->sendAllRecipients($recipients);
    }

    /**
     * @param Recipient[] $recipients
     * @throws NoMailFoundException
     */
    public function sendAllRecipients(array $recipients): int
    {
        $unsubscribedEmails = $this->getUnsubscribedEmails();
        /** @var int $maxNbRetry */
        $maxNbRetry = $this->parameters->get('lle_hermes.recipient_error_retry');
        $errorEmails = array_flip(array_column($this->emailErrorRepository->findEmailsInError($maxNbRetry), 'email'));
        $nb = 0;
        /** @var array<int, Mail> $mails the mails of the recipients, whose totals are updated when the loop ends */
        $mails = [];

        try {
            foreach ($recipients as $recipient) {
                $mail = $recipient->getMail() ?? $recipient->getCcMail();
                if (!$mail) {
                    throw new NoMailFoundException($recipient->getId() ?? 0);
                }
                $mails[spl_object_id($mail)] = $mail;

                if ($this->processRecipient($mail, $recipient, $unsubscribedEmails, $errorEmails)) {
                    $nb++;
                }
            }
        } finally {
            // a closed entity manager (the exception comes from Doctrine) would raise again and hide the first error
            if ($this->em->isOpen()) {
                foreach ($mails as $mail) {
                    $this->updateMail($mail);
                }
            }
        }

        return $nb;
    }

    /**
     * The recipient is saved as soon as it is done (one flush): if the process stops, the next run does not send it
     * again. The totals and the status of the mail are not: they are computed once per mail when the loop ends.
     *
     * @param array<string, array{global: bool, types: int[]}> $unsubscribedEmails
     * @param array<string, int> $errorEmails the emails in error, as keys
     */
    private function processRecipient(
        Mail $mail,
        Recipient $recipient,
        array $unsubscribedEmails,
        array $errorEmails,
    ): bool {
        $template = $mail->getTemplate();

        // Unsubscriptions are disabled depending on whether the email template takes them into account or not.
        if (
            $template && $template->isUnsubscriptions()
            && $this->isUnsubscribed(
                $unsubscribedEmails,
                (string)$recipient->getToEmail(),
                $template->getTypeTemplate()?->getId()
            )
        ) {
            $recipient->setStatus(Recipient::STATUS_UNSUBSCRIBED);
            $this->em->flush();

            return false;
        }

        if ($template && !$template->hasSendToErrors() && isset($errorEmails[(string)$recipient->getToEmail()])) {
            $recipient->setStatus(Recipient::STATUS_ERROR);
            $this->errorLogger->logError('Email was not sent to recipient in error', $recipient);
            $this->em->flush();

            return false;
        }

        $sent = $this->send($mail, $recipient);
        $this->em->flush();

        return $sent;
    }

    /**
     * @return array<string, array{global: bool, types: int[]}> indexed by lowercase email
     */
    public function getUnsubscribedEmails(): array
    {
        $unsubscribedEmails = [];
        foreach ($this->unsubscribeEmailRepository->findEmailsUnsubscribed() as $row) {
            $email = strtolower($row['email']);
            $unsubscribedEmails[$email] ??= ['global' => false, 'types' => []];

            if ($row['typeTemplateId'] === null) {
                $unsubscribedEmails[$email]['global'] = true;
            } else {
                $unsubscribedEmails[$email]['types'][] = (int)$row['typeTemplateId'];
            }
        }

        return $unsubscribedEmails;
    }

    /**
     * An email is unsubscribed from every template, or only from some template types.
     *
     * @param array<string, array{global: bool, types: int[]}> $unsubscribedEmails
     */
    public function isUnsubscribed(array $unsubscribedEmails, string $email, ?int $typeTemplateId): bool
    {
        $unsubscription = $unsubscribedEmails[strtolower($email)] ?? null;
        if (!$unsubscription) {
            return false;
        }

        if ($unsubscription['global']) {
            return true;
        }

        return $typeTemplateId !== null && in_array($typeTemplateId, $unsubscription['types'], true);
    }

    protected function send(Mail $mail, Recipient $recipient, bool $updateSendingDate = true): bool
    {
        try {
            $mailer = $mail->getDsn() ? $this->transportFactory->getMailer($mail->getDsn()) : $this->mailer;

            $mailer->send($this->mailBuilder->buildMail($mail, $recipient));
            $recipient->setStatus(Recipient::STATUS_SENT);

            if ($updateSendingDate) {
                $mail->setSendingDate(new DateTime());
            }

            return true;
        } catch (RfcComplianceException $e) {
            // Invalid address format: retrying cannot succeed
            $recipient->setStatus(Recipient::STATUS_ERROR);
            $this->errorLogger->logError('RFC error with message : ' . $e->getMessage(), $recipient);

            return false;
        } catch (TwigError $e) {
            // Template refused by the sandbox, invalid or failing on this recipient's data: retrying
            // cannot succeed. The mail keeps its status so that its other recipients are sent.
            $recipient->setStatus(Recipient::STATUS_ERROR);
            $this->errorLogger->logError(self::TEMPLATE_ERROR_PREFIX . $e->getRawMessage(), $recipient);

            return false;
        } catch (TransportExceptionInterface $e) {
            $this->handleSendFailure($recipient);
            $this->errorLogger
                ->logError('Transport error with message : ' . $e->getMessage(), $recipient);

            return false;
        } catch (Exception $e) {
            $recipient->setStatus(Recipient::STATUS_ERROR);
            $this->errorLogger->logError('Generic error with message : ' . $e->getMessage(), $recipient);
            $mail->setStatus(Mail::STATUS_ERROR);

            return false;
        } catch (\Throwable $e) {
            // An Error (a type error in a template function, a value that PHP refuses...) is not an Exception: it
            // would stop the command with the recipient still "sending", and the next run would start again with it,
            // before every recipient behind it. The mail keeps its status so that its other recipients are sent.
            $recipient->setStatus(Recipient::STATUS_ERROR);
            $this->errorLogger->logError('Fatal error with message : ' . $e->getMessage(), $recipient);

            return false;
        }
    }

    /**
     * The totals and the status of the mail, from its recipients (the ones sent again are not counted): one pass over
     * them, once per mail when the loop ends, not four passes after each recipient.
     */
    protected function updateMail(Mail $mail): void
    {
        $counts = [];
        $total = 0;
        foreach ($mail->getAllRecipients() as $recipient) {
            $status = $recipient->getStatus();
            if ($status === Recipient::STATUS_RESENT) {
                continue;
            }

            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $total++;
        }

        $totalRetry = $counts[Recipient::STATUS_RETRY] ?? 0;

        $mail
            ->setTotalSended($counts[Recipient::STATUS_SENT] ?? 0)
            ->setTotalUnsubscribed($counts[Recipient::STATUS_UNSUBSCRIBED] ?? 0)
            ->setTotalError($counts[Recipient::STATUS_ERROR] ?? 0)
            ->setTotalToSend($total);

        $totalRecipientsToSend = $mail->getTotalToSend() - $mail->getTotalUnsubscribed();
        $totalRecipientsSent = $mail->getTotalSended() + $mail->getTotalError();

        if ($totalRetry === 0) {
            if ($mail->getTotalError() === $totalRecipientsToSend) {
                $mail->setStatus(Mail::STATUS_ERROR);
            } elseif ($totalRecipientsSent === $totalRecipientsToSend) {
                $mail->setStatus($mail->getTotalError() > 0 ? Mail::STATUS_SENT_WITH_ERRORS : Mail::STATUS_SENT);
            }
        }

        $this->em->flush();
    }

    protected function handleSendFailure(Recipient $recipient): void
    {
        /** @var int $maxRetry */
        $maxRetry = $this->parameters->get('lle_hermes.recipient_max_retry');
        $currentRetryCount = $recipient->getRetryCount();

        if ($currentRetryCount < $maxRetry) {
            $newRetryCount = $currentRetryCount + 1;
            $recipient
                ->setStatus(Recipient::STATUS_RETRY)
                ->setRetryCount($newRetryCount);

            $mail = $recipient->getMail() ?? $recipient->getCcMail();
            $mail?->setSendAtDate((new DateTime())->add($this->computeRetryDelay($newRetryCount)));
        } else {
            $recipient->setStatus(Recipient::STATUS_ERROR);
        }
    }

    protected function computeRetryDelay(int $retryCount): DateInterval
    {
        return match (true) {
            $retryCount <= 1 => new DateInterval('PT1M'),
            $retryCount === 2 => new DateInterval('PT1H'),
            default => new DateInterval('P1D'),
        };
    }

    public function sendRecipient(Recipient $recipient): int
    {
        $mail = $recipient->getMail() ?? $recipient->getCcMail();
        if (!$mail) {
            throw new NoMailFoundException($recipient->getId() ?? 0);
        }

        return $this->send($mail, $recipient, false) ? 1 : 0;
    }
}
