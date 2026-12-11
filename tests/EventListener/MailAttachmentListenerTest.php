<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\EventListener\MailAttachmentListener;
use Lle\HermesBundle\Service\AttachmentService;
use PHPUnit\Framework\TestCase;

/**
 * The attachments of a mail are deleted only once the mail is really deleted: a delete refused before
 * (mail being sent, voter...) keeps them.
 */
class MailAttachmentListenerTest extends TestCase
{
    private const string ATTACHMENT_PATH = '/attachments/mail-1/';

    public function testTheAttachmentsAreDeletedOnceTheMailIsDeleted(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->once())->method('delete')->with(self::ATTACHMENT_PATH);
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testTheAttachmentsAreKeptUntilTheFlushIsDone(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
    }

    public function testAMailNotRemovedByTheFlushKeepsItsAttachments(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testAClearForgetsTheRemovedMails(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
        $listener->onClear(new OnClearEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testAFailedFlushDeletesNothingAtTheNextFlush(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        // the commit fails after postRemove: rollback, no postFlush
        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
        // next flush, the mail is still in the database
        $listener->preFlush(new PreFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testAMailRemovedBeforeTheFlushIsDeletedByIt(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->once())->method('delete')->with(self::ATTACHMENT_PATH);
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->preFlush(new PreFlushEventArgs($entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testAResetForgetsTheRemovedMails(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->method('getAttachmentPath')->willReturn(self::ATTACHMENT_PATH);
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $mail = new Mail();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($mail, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($mail, $entityManager));
        $listener->reset();
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }

    public function testTheOtherEntitiesAreIgnored(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->expects($this->never())->method('getAttachmentPath');
        $attachmentService->expects($this->never())->method('delete');
        $listener = new MailAttachmentListener($attachmentService);
        $template = new Template();
        $entityManager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($template, $entityManager));
        $listener->postRemove(new PostRemoveEventArgs($template, $entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
    }
}
