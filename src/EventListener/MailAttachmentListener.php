<?php

declare(strict_types=1);

namespace Lle\HermesBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Service\AttachmentService;

/**
 * Deletes the attachments of a mail once the mail is really deleted, whoever deletes it: a delete refused before
 * (mail being sent, voter...) or a failed flush keeps them.
 *
 * - preRemove: the path is noted while the mail still has its id (Doctrine sets it to null before postRemove);
 * - postRemove: the mail is deleted in the database;
 * - postFlush: the transaction is committed, the files can go.
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class MailAttachmentListener
{
    /** @var array<int, string> attachment paths of the mails to delete, by object id */
    protected array $scheduledPaths = [];

    /** @var string[] attachment paths of the mails deleted in the database */
    protected array $removedPaths = [];

    public function __construct(
        protected AttachmentService $attachmentService,
    ) {
    }

    public function preRemove(PreRemoveEventArgs $event): void
    {
        $mail = $event->getObject();
        if ($mail instanceof Mail) {
            $this->scheduledPaths[spl_object_id($mail)] = $this->attachmentService->getAttachmentPath($mail);
        }
    }

    public function postRemove(PostRemoveEventArgs $event): void
    {
        $objectId = spl_object_id($event->getObject());
        if (isset($this->scheduledPaths[$objectId])) {
            $this->removedPaths[] = $this->scheduledPaths[$objectId];
            unset($this->scheduledPaths[$objectId]);
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        $removedPaths = $this->removedPaths;
        $this->reset();

        foreach ($removedPaths as $path) {
            $this->attachmentService->delete($path);
        }
    }

    public function onClear(OnClearEventArgs $event): void
    {
        $this->reset();
    }

    protected function reset(): void
    {
        $this->scheduledPaths = [];
        $this->removedPaths = [];
    }
}
