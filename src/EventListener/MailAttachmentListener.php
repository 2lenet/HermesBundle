<?php

declare(strict_types=1);

namespace Lle\HermesBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Service\AttachmentService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Deletes the attachment directory of a mail once the mail is deleted through EntityManager::remove() (not by a DQL
 * or SQL DELETE): a delete refused before (mail being sent, voter...) or a failed flush keeps it.
 *
 * - preRemove: the path is noted while the mail still has its id (Doctrine sets it to null before postRemove);
 * - postRemove: the mail is deleted in the database, but the transaction can still fail;
 * - postFlush: the transaction is committed, the files can go.
 *
 * A failed commit has no postFlush: preFlush forgets the mails of the previous flush, and reset() (worker between two
 * messages) forgets everything, so a mail still in the database never loses its attachments.
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::preFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class MailAttachmentListener implements ResetInterface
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
        $mail = $event->getObject();
        if (!$mail instanceof Mail) {
            return;
        }

        $objectId = spl_object_id($mail);
        if (isset($this->scheduledPaths[$objectId])) {
            $this->removedPaths[] = $this->scheduledPaths[$objectId];
            unset($this->scheduledPaths[$objectId]);
        }
    }

    /**
     * Only the removed paths: the scheduled ones come from remove() calls made before this flush.
     */
    public function preFlush(PreFlushEventArgs $event): void
    {
        $this->removedPaths = [];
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

    public function reset(): void
    {
        $this->scheduledPaths = [];
        $this->removedPaths = [];
    }
}
