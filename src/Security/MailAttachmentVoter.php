<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Service\MultiTenantManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The files attached to a mail follow the rights of the mail (show to read, edit to add or delete) and its tenant.
 *
 * @extends Voter<string, EntityFileInterface|Mail>
 */
class MailAttachmentVoter extends Voter
{
    public const string READ = 'ROLE_HERMES_MAIL_READATTACHMENT';
    public const string WRITE = 'ROLE_HERMES_MAIL_WRITEATTACHMENT';
    public const string DELETE = 'ROLE_HERMES_MAIL_DELETEATTACHMENT';

    public function __construct(
        protected EntityManagerInterface $em,
        protected Security $security,
        protected MultiTenantManager $multiTenantManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::WRITE, self::DELETE], true)
            && ($subject instanceof EntityFileInterface || $subject instanceof Mail);
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        if (!$this->security->isGranted('ROLE_HERMES_MAIL_' . ($attribute === self::READ ? 'SHOW' : 'EDIT'))) {
            return false;
        }

        $mail = $subject instanceof Mail
            ? $subject
            : $this->em->getRepository(Mail::class)->find($subject->getEntityId());

        return $mail !== null && $this->multiTenantManager->isOwner($mail);
    }
}
