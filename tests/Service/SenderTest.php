<?php

namespace App\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Exception\NoMailFoundException;
use Lle\HermesBundle\Repository\EmailErrorRepository;
use Lle\HermesBundle\Repository\RecipientRepository;
use Lle\HermesBundle\Repository\UnsubscribeEmailRepository;
use Lle\HermesBundle\Service\ErrorLogger;
use Lle\HermesBundle\Service\MailBuilder;
use Lle\HermesBundle\Service\MailTransportFactory;
use Lle\HermesBundle\Service\Sender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\LoaderInterface;
use Twig\Sandbox\SecurityNotAllowedFilterError;

/**
 * Class SenderTest
 * @package phpunit\Unit\Service
 *
 * @author 2LE <2le@2le.net>
 */
class SenderTest extends TestCase
{
    public function testSendAllMails(): void
    {
        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $this->getMockMailBuilder(),
            $this->getMockParameterBag(),
            $this->getMockRecipientRepository(),
            $this->getMockUnsubscribeEmailRepository(),
            $this->getMockErrorLogger(),
        );
        self::assertEquals(1, $sender->sendAllMails());
    }

    public function testHandleSendFailureProgressivelyRetries(): void
    {
        $parameterBag = $this->createMock(ParameterBagInterface::class);
        $parameterBag->method('get')->willReturnMap([
            ['lle_hermes.recipient_max_retry', 3],
        ]);

        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $this->getMockMailBuilder(),
            $parameterBag,
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            $this->getMockErrorLogger(),
        );

        $reflection = new \ReflectionClass(Sender::class);
        $handleSendFailure = $reflection->getMethod('handleSendFailure');

        $mail = new Mail();
        $recipient = new Recipient();
        $recipient->setMail($mail);
        $recipient->setToEmail('john.doe@test.com');
        $recipient->setStatus(Recipient::STATUS_SENDING);

        // 1st failure → RETRY, mail rescheduled +1 min
        $before = new \DateTime();
        $handleSendFailure->invoke($sender, $recipient);
        self::assertSame(Recipient::STATUS_RETRY, $recipient->getStatus());
        self::assertSame(1, $recipient->getRetryCount());
        $sendAtDate = $mail->getSendAtDate();
        self::assertNotNull($sendAtDate);
        $expected = (clone $before)->add(new \DateInterval('PT1M'));
        self::assertEqualsWithDelta($expected->getTimestamp(), $sendAtDate->getTimestamp(), 5);

        // 2nd failure → RETRY, mail rescheduled +1 hour
        $before = new \DateTime();
        $handleSendFailure->invoke($sender, $recipient);
        self::assertSame(Recipient::STATUS_RETRY, $recipient->getStatus());
        self::assertSame(2, $recipient->getRetryCount());
        $sendAtDate = $mail->getSendAtDate();
        self::assertNotNull($sendAtDate);
        $expected = (clone $before)->add(new \DateInterval('PT1H'));
        self::assertEqualsWithDelta($expected->getTimestamp(), $sendAtDate->getTimestamp(), 5);

        // 3rd failure → RETRY, mail rescheduled +1 day
        $before = new \DateTime();
        $handleSendFailure->invoke($sender, $recipient);
        self::assertSame(Recipient::STATUS_RETRY, $recipient->getStatus());
        self::assertSame(3, $recipient->getRetryCount());
        $sendAtDate = $mail->getSendAtDate();
        self::assertNotNull($sendAtDate);
        $expected = (clone $before)->add(new \DateInterval('P1D'));
        self::assertEqualsWithDelta($expected->getTimestamp(), $sendAtDate->getTimestamp(), 5);

        // 4th failure → ERROR
        $handleSendFailure->invoke($sender, $recipient);
        self::assertSame(Recipient::STATUS_ERROR, $recipient->getStatus());
        self::assertSame(3, $recipient->getRetryCount());
    }

    public function testGetUnsubscribedEmailsGroupsByEmail(): void
    {
        $repository = $this->createMock(UnsubscribeEmailRepository::class);
        $repository->method('findEmailsUnsubscribed')->willReturn([
            ['email' => 'Global@Email.com', 'typeTemplateId' => null],
            ['email' => 'typed@email.com', 'typeTemplateId' => 2],
            ['email' => 'typed@email.com', 'typeTemplateId' => '3'],
        ]);

        self::assertSame([
            'global@email.com' => ['global' => true, 'types' => []],
            'typed@email.com' => ['global' => false, 'types' => [2, 3]],
        ], $this->getSender($repository)->getUnsubscribedEmails());
    }

    public function testIsUnsubscribed(): void
    {
        $sender = $this->getSender($this->createMock(UnsubscribeEmailRepository::class));
        $unsubscribedEmails = [
            'global@email.com' => ['global' => true, 'types' => []],
            'typed@email.com' => ['global' => false, 'types' => [2]],
        ];

        // Global unsubscription blocks every template, typed or not
        self::assertTrue($sender->isUnsubscribed($unsubscribedEmails, 'GLOBAL@email.com', 2));
        self::assertTrue($sender->isUnsubscribed($unsubscribedEmails, 'global@email.com', null));
        // Typed unsubscription only blocks templates of that type
        self::assertTrue($sender->isUnsubscribed($unsubscribedEmails, 'typed@email.com', 2));
        self::assertFalse($sender->isUnsubscribed($unsubscribedEmails, 'typed@email.com', 3));
        self::assertFalse($sender->isUnsubscribed($unsubscribedEmails, 'typed@email.com', null));
        self::assertFalse($sender->isUnsubscribed($unsubscribedEmails, 'other@email.com', 2));
    }

    protected function getSender(UnsubscribeEmailRepository $unsubscribeEmailRepository): Sender
    {
        return new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $this->getMockMailBuilder(),
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $unsubscribeEmailRepository,
            $this->getMockErrorLogger(),
        );
    }

    public function testSendSetsErrorWithoutRetryOnInvalidAddress(): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')
            ->willThrowException(new RfcComplianceException('Email "contactcastelhouse.fr" is invalid.'));

        $parameterBag = $this->createMock(ParameterBagInterface::class);
        $parameterBag->method('get')->willReturnMap([
            ['lle_hermes.recipient_max_retry', 3],
        ]);

        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $mailBuilder,
            $parameterBag,
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            $this->getMockErrorLogger(),
        );

        $mail = new Mail();
        $recipient = new Recipient();
        $recipient->setCcMail($mail);
        $recipient->setToEmail('contactcastelhouse.fr');
        $recipient->setStatus(Recipient::STATUS_SENDING);

        $send = (new \ReflectionClass(Sender::class))->getMethod('send');

        self::assertFalse($send->invoke($sender, $mail, $recipient));
        self::assertSame(Recipient::STATUS_ERROR, $recipient->getStatus());
        self::assertSame(0, $recipient->getRetryCount());
        self::assertNull($mail->getSendAtDate());
    }

    /**
     * @return array<string, array{\Throwable, string}>
     */
    public static function templateErrorProvider(): array
    {
        return [
            'forbidden construct' => [
                new SecurityNotAllowedFilterError('Filter "map" is not allowed.', 'map'),
                'Template error: Filter "map" is not allowed.',
            ],
            'syntax error' => [
                new SyntaxError('Unexpected end of template.'),
                'Template error: Unexpected end of template.',
            ],
        ];
    }

    #[DataProvider('templateErrorProvider')]
    public function testTemplateErrorFailsTheRecipientOnlyWithoutRetry(\Throwable $error, string $message): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willThrowException($error);
        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
        );
        $mail = new Mail();
        $mail->setStatus(Mail::STATUS_SENDING);
        $recipient = new Recipient();
        $recipient->setMail($mail);
        $recipient->setToEmail('guest@example.com');
        $recipient->setStatus(Recipient::STATUS_SENDING);
        $send = (new \ReflectionClass(Sender::class))->getMethod('send');

        $sent = $send->invoke($sender, $mail, $recipient);

        self::assertFalse($sent);
        self::assertSame(Recipient::STATUS_ERROR, $recipient->getStatus());
        self::assertSame($message, $recipient->getErrorMessage());
        self::assertSame(0, $recipient->getRetryCount());
        self::assertSame(Mail::STATUS_SENDING, $mail->getStatus());
    }

    /**
     * Audit S11: an Error is not an Exception. It used to leave the recipient "sending" and stop the command.
     */
    public function testAnErrorOfTheRenderingFailsTheRecipientOnly(): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willThrowException(new \TypeError('Argument #1 must be of type string'));
        $sender = $this->newSender($mailBuilder);
        [$mail, $recipient] = $this->newMailAndRecipient();

        $sent = (new \ReflectionClass(Sender::class))->getMethod('send')->invoke($sender, $mail, $recipient);

        self::assertFalse($sent);
        self::assertSame(Recipient::STATUS_ERROR, $recipient->getStatus());
        self::assertSame(
            'Fatal error with message : Argument #1 must be of type string',
            $recipient->getErrorMessage(),
        );
        self::assertSame(0, $recipient->getRetryCount());
        self::assertSame(Mail::STATUS_SENDING, $mail->getStatus());
    }

    public function testTheRecipientsAfterOneThatFailsWithAnErrorAreStillSent(): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturnCallback(
            static fn (Mail $mail, Recipient $recipient): Email => $recipient->getToEmail() === 'bad@example.com'
                ? throw new \Error('boom')
                : (new Email())->from('a@example.com')->to('b@example.com')->text('hi'),
        );
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send');
        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $mailer,
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
        );
        $mail = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $bad = (new Recipient())->setMail($mail)->setToEmail('bad@example.com')->setStatus(Recipient::STATUS_SENDING);
        $good = (new Recipient())->setMail($mail)->setToEmail('good@example.com')->setStatus(Recipient::STATUS_SENDING);

        self::assertSame(1, $sender->sendAllRecipients([$bad, $good]));
        self::assertSame(Recipient::STATUS_ERROR, $bad->getStatus());
        self::assertSame(Recipient::STATUS_SENT, $good->getStatus());
    }

    /**
     * Audit S9: the DSN of a mail is only used with an allowed scheme, and its error never repeats it.
     */
    public function testAMailWithADsnOfAnotherSchemeIsNotSent(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->expects(self::never())->method('buildMail');
        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $mailer,
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
            new MailTransportFactory(new ParameterBag([])),
        );
        [$mail, $recipient] = $this->newMailAndRecipient();
        $mail->setDsn('sendmail://user:secret@default?command=/bin/touch%20/tmp/pwned');

        $sent = (new \ReflectionClass(Sender::class))->getMethod('send')->invoke($sender, $mail, $recipient);

        self::assertFalse($sent);
        self::assertSame(Recipient::STATUS_ERROR, $recipient->getStatus());
        self::assertStringContainsString('"sendmail" is not allowed', (string)$recipient->getErrorMessage());
        self::assertStringNotContainsString('secret', (string)$recipient->getErrorMessage());
    }

    public function testAMailWithAReferenceIsSentByTheTransportOfTheConfiguration(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $transportMailer = $this->createMock(MailerInterface::class);
        $transportMailer->expects(self::once())->method('send');
        $factory = $this->createMock(MailTransportFactory::class);
        $factory->expects(self::once())->method('getMailer')->with('@marketing')->willReturn($transportMailer);
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturn(
            (new Email())->from('a@example.com')->to('b@example.com')->text('hi'),
        );
        $sender = new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $mailer,
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
            $factory,
        );
        [$mail, $recipient] = $this->newMailAndRecipient();
        $mail->setDsn('@marketing');

        $sent = (new \ReflectionClass(Sender::class))->getMethod('send')->invoke($sender, $mail, $recipient);

        self::assertTrue($sent);
        self::assertSame(Recipient::STATUS_SENT, $recipient->getStatus());
    }

    /**
     * Audit Q2: a recipient is saved as soon as it is done (one flush, so that it is not sent again if the process
     * stops); the totals and the status of the mail are computed once when the loop ends.
     */
    public function testOneFlushPerRecipientAndOneUpdateOfTheMailPerRun(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        $em->expects(self::exactly(5 + 1))->method('flush');
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturn(new Email());
        $sender = new Sender(
            $em,
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
        );
        $mail = (new Mail())->setStatus(Mail::STATUS_SENDING);
        for ($i = 0; $i < 5; $i++) {
            $mail->addRecipient(
                (new Recipient())->setToEmail("r$i@example.com")->setStatus(Recipient::STATUS_SENDING),
            );
        }

        $sent = $sender->sendAllRecipients($mail->getAllRecipients()->toArray());

        self::assertSame(5, $sent);
        self::assertSame(5, $mail->getTotalSended());
        self::assertSame(5, $mail->getTotalToSend());
        self::assertSame(Mail::STATUS_SENT, $mail->getStatus());
    }

    public function testTheMailsAreUpdatedEvenWhenTheLoopStopsOnARecipientWithoutMail(): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturn(new Email());
        $sender = $this->newSender($mailBuilder);
        $mail = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $first = (new Recipient())->setToEmail('first@example.com')->setStatus(Recipient::STATUS_SENDING);
        $mail->addRecipient($first);
        $orphan = (new Recipient())->setToEmail('orphan@example.com')->setStatus(Recipient::STATUS_SENDING);

        try {
            $sender->sendAllRecipients([$first, $orphan]);
            self::fail('A recipient without mail is refused.');
        } catch (NoMailFoundException) {
            self::assertSame(Recipient::STATUS_SENT, $first->getStatus());
            self::assertSame(1, $mail->getTotalSended());
            self::assertSame(Mail::STATUS_SENT, $mail->getStatus());
        }
    }

    public function testTheRecipientsOfSeveralMailsAreCountedPerMail(): void
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturnCallback(
            static fn (Mail $mail, Recipient $recipient): Email => $recipient->getToEmail() === 'bad@example.com'
                ? throw new RfcComplianceException('Invalid address')
                : new Email(),
        );
        $sender = $this->newSender($mailBuilder);
        $one = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $two = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $one->addRecipient((new Recipient())->setToEmail('a@example.com')->setStatus(Recipient::STATUS_SENDING));
        $one->addRecipient((new Recipient())->setToEmail('b@example.com')->setStatus(Recipient::STATUS_SENDING));
        $two->addRecipient((new Recipient())->setToEmail('bad@example.com')->setStatus(Recipient::STATUS_SENDING));

        $sender->sendAllRecipients(
            array_merge($one->getAllRecipients()->toArray(), $two->getAllRecipients()->toArray()),
        );

        self::assertSame(2, $one->getTotalSended());
        self::assertSame(Mail::STATUS_SENT, $one->getStatus());
        self::assertSame(0, $two->getTotalSended());
        self::assertSame(1, $two->getTotalError());
        self::assertSame(Mail::STATUS_ERROR, $two->getStatus());
    }

    private function newSender(MailBuilder $mailBuilder): Sender
    {
        return new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $mailBuilder,
            $this->getMockParameterBag(),
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            new ErrorLogger($this->getMockEntityManager()),
        );
    }

    /**
     * @return array{Mail, Recipient}
     */
    private function newMailAndRecipient(): array
    {
        $mail = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $recipient = (new Recipient())
            ->setMail($mail)
            ->setToEmail('guest@example.com')
            ->setStatus(Recipient::STATUS_SENDING);

        return [$mail, $recipient];
    }

    /**
     * @return array<string, array{string, string[], string, int, int}>
     */
    public static function sendAllRecipientsProvider(): array
    {
        return [
            'main sent, cc in error' => [
                Recipient::STATUS_SENT,
                [Recipient::STATUS_ERROR, Recipient::STATUS_ERROR],
                Mail::STATUS_SENT_WITH_ERRORS,
                1,
                2,
            ],
            'main in error, cc sent' => [
                Recipient::STATUS_ERROR,
                [Recipient::STATUS_SENT, Recipient::STATUS_SENT],
                Mail::STATUS_SENT_WITH_ERRORS,
                2,
                1,
            ],
            'all sent' => [Recipient::STATUS_SENT, [Recipient::STATUS_SENT], Mail::STATUS_SENT, 2, 0],
            'all in error' => [Recipient::STATUS_ERROR, [Recipient::STATUS_ERROR], Mail::STATUS_ERROR, 0, 2],
            'cc still retrying' => [Recipient::STATUS_SENT, [Recipient::STATUS_RETRY], Mail::STATUS_SENDING, 1, 0],
        ];
    }

    /**
     * Expected recipient statuses are obtained by making the sending fail for the recipients concerned
     *
     * @dataProvider sendAllRecipientsProvider
     * @param string[] $ccStatuses
     */
    public function testSendAllRecipientsTakesCcRecipientsIntoAccount(
        string $mainStatus,
        array $ccStatuses,
        string $expectedStatus,
        int $expectedSent,
        int $expectedError,
    ): void {
        $mail = new Mail();
        $mail->setStatus(Mail::STATUS_SENDING);
        $outcomes = ['to@email.com' => $mainStatus];
        $mail->addRecipient((new Recipient())->setToEmail('to@email.com')->setStatus(Recipient::STATUS_SENDING));
        foreach ($ccStatuses as $key => $ccStatus) {
            $outcomes['cc' . $key . '@email.com'] = $ccStatus;
            $mail->addCcRecipient(
                (new Recipient())->setToEmail('cc' . $key . '@email.com')->setStatus(Recipient::STATUS_SENDING)
            );
        }

        $sender = $this->getSenderWithOutcomes($outcomes);
        $sender->sendAllRecipients($mail->getAllRecipients()->toArray());

        foreach ($mail->getAllRecipients() as $recipient) {
            self::assertSame($outcomes[(string)$recipient->getToEmail()] ?? null, $recipient->getStatus());
        }
        self::assertSame($expectedStatus, $mail->getStatus());
        self::assertSame(1 + count($ccStatuses), $mail->getTotalToSend());
        self::assertSame($expectedSent, $mail->getTotalSended());
        self::assertSame($expectedError, $mail->getTotalError());
    }

    /**
     * Sender whose sending ends up with the given recipient status, indexed by email:
     * an invalid address gives an error, a transport error gives a retry.
     *
     * @param array<string, string> $outcomes
     */
    protected function getSenderWithOutcomes(array $outcomes): Sender
    {
        $mailBuilder = $this->createMock(MailBuilder::class);
        $mailBuilder->method('buildMail')->willReturnCallback(
            function (Mail $mail, Recipient $recipient) use ($outcomes): Email {
                return match ($outcomes[$recipient->getToEmail()] ?? Recipient::STATUS_SENT) {
                    Recipient::STATUS_ERROR => throw new RfcComplianceException('Invalid address'),
                    Recipient::STATUS_RETRY => throw new TransportException('Transport error'),
                    default => new Email(),
                };
            }
        );

        $parameterBag = $this->createMock(ParameterBagInterface::class);
        $parameterBag->method('get')->willReturnMap([
            ['lle_hermes.recipient_max_retry', 3],
            ['lle_hermes.recipient_error_retry', 3],
        ]);

        return new Sender(
            $this->getMockEntityManager(),
            $this->getMockEmailErrorRepository(),
            $this->getMockMailer(),
            $mailBuilder,
            $parameterBag,
            $this->createMock(RecipientRepository::class),
            $this->createMock(UnsubscribeEmailRepository::class),
            $this->getMockErrorLogger(),
        );
    }

    protected function getMockMailer(): MailerInterface
    {
        return $this->createMock(MailerInterface::class);
    }

    protected function getMockEmailErrorRepository(): EmailErrorRepository
    {
        $repository = $this->createMock(EmailErrorRepository::class);

        return $repository;
    }

    protected function getMockEntityManager(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);

        return $em;
    }

    protected function getMockParameterBag(): ParameterBagInterface
    {
        return $this->createMock(ParameterBagInterface::class);
    }

    protected function getMockErrorLogger(): ErrorLogger
    {
        return $this->createMock(ErrorLogger::class);
    }

    protected function getMockRecipientRepository(): RecipientRepository
    {
        $template = $this->getTemplate();
        $mail = $this->getMail($template);
        $recipient = $this->getRecipient($mail);

        $repository = $this->createMock(RecipientRepository::class);
        $repository->expects(self::exactly(1))
            ->method('findRecipientsSending')
            ->with(self::equalTo(Recipient::STATUS_SENDING), self::equalTo(Mail::STATUS_SENDING), self::equalTo(10))
            ->willReturn([$recipient]);

        $repository->method('findBy')->willReturn([$recipient]);

        return $repository;
    }

    protected function getMockUnsubscribeEmailRepository(): UnsubscribeEmailRepository
    {
        $repository = $this->createMock(UnsubscribeEmailRepository::class);
        $repository->expects(self::exactly(1))
            ->method('findEmailsUnsubscribed')
            ->willReturn([['email' => 'unsubscribe@email.com', 'typeTemplateId' => null]]);

        return $repository;
    }

    protected function getMockMailBuilder(): MailBuilder
    {
        return $this->createMock(MailBuilder::class);
    }

    protected function getTemplate(): Template
    {
        $template = new Template();
        $template->setId(1);
        $template->setLibelle('template_libelle');
        $template->setSubject('template_subject');
        $template->setSenderEmail('no-reply@email.com');
        $template->setText('template_text');
        $template->setCode('template_code');
        $template->setHtml('template_html');

        return $template;
    }

    protected function getMail(Template $template): Mail
    {
        $mail = new Mail();
        $mail->setId(1);
        $mail->setTemplate($template);
        $mail->setSubject((string)$template->getSubject());
        $mail->setHtml($template->getHtml());
        $mail->setText($template->getText());
        $mail->setTotalToSend(1);
        $mail->setStatus(Mail::STATUS_SENDING);

        return $mail;
    }

    protected function getRecipient(Mail $mail): Recipient
    {
        $recipient = new Recipient();
        $recipient->setId(1);
        $recipient->setMail($mail);
        $recipient->setToEmail('john.doe@test.com');
        $recipient->setStatus(Recipient::STATUS_SENDING);

        return $recipient;
    }
}
