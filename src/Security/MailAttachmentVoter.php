<?php

namespace Lle\HermesBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Entity\Mail;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Roles of the `mail_attached_file` entity-file configuration (see LleHermesExtension::prepend()).
 *
 * Reading and deleting a file are asked with the file (EntityFile), writing with the mail itself. Each verb has its own
 * role, given to the users independently, and the mail must belong to the tenant of the user.
 *
 * The attributes asked to entity-file-bundle have no `ROLE_` prefix on purpose: a role given as is to a user would be
 * granted by the role voter, without this voter and its tenant check.
 */
class MailAttachmentVoter extends Voter
{
    public const string READ = 'HERMES_MAIL_ENTITYFILE_READ';
    public const string WRITE = 'HERMES_MAIL_ENTITYFILE_WRITE';
    public const string DELETE = 'HERMES_MAIL_ENTITYFILE_DELETE';

    private const array ROLES = [
        self::READ => 'ROLE_HERMES_MAIL_ENTITYFILE_READ',
        self::WRITE => 'ROLE_HERMES_MAIL_ENTITYFILE_WRITE',
        self::DELETE => 'ROLE_HERMES_MAIL_ENTITYFILE_DELETE',
    ];

    public function __construct(
        protected EntityManagerInterface $em,
        protected ParameterBagInterface $parameterBag,
        protected Security $security,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return array_key_exists($attribute, self::ROLES);
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        if (!$this->security->isGranted(self::ROLES[$attribute])) {
            return false;
        }

        if ($this->isMultiTenantEnabled()) {
            $mail = $this->getMail($subject);
            if (!$mail) {
                return false;
            }

            $tenantId = $this->getTenantId($token);
            if ($tenantId && $mail->getTenantId() !== $tenantId) {
                return false;
            }
        }

        return true;
    }

    protected function getMail(mixed $subject): ?Mail
    {
        if ($subject instanceof Mail) {
            return $subject;
        }
        if ($subject instanceof EntityFileInterface) {
            return $this->em->getRepository(Mail::class)->find($subject->getEntityId());
        }

        return null;
    }

    public function isMultiTenantEnabled(): bool
    {
        if ($this->parameterBag->get('lle_hermes.tenant_class')) {
            return true;
        }

        return false;
    }

    public function getTenantId(TokenInterface $token): ?int
    {
        /** @var ?MultiTenantInterface $user */
        /** @phpstan-ignore-next-line */
        $user = $token->getUser();

        return $user?->getTenantId();
    }
}
