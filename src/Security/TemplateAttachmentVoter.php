<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\HermesBundle\Contracts\TemplateInterface;
use Lle\HermesBundle\Service\MultiTenantManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The files attached to a template follow the rights of the template (show to read, edit to add or delete): those of
 * the templates for a shared one, those of the personalized templates, and the tenant, for the others.
 *
 * @extends Voter<string, EntityFileInterface|TemplateInterface>
 */
class TemplateAttachmentVoter extends Voter
{
    public const string READ = 'ROLE_HERMES_TEMPLATE_READATTACHMENT';
    public const string WRITE = 'ROLE_HERMES_TEMPLATE_WRITEATTACHMENT';
    public const string DELETE = 'ROLE_HERMES_TEMPLATE_DELETEATTACHMENT';

    /**
     * @param class-string<TemplateInterface> $templateClass
     */
    public function __construct(
        protected EntityManagerInterface $em,
        protected Security $security,
        protected MultiTenantManager $multiTenantManager,
        #[Autowire(param: 'lle_hermes.template_class')]
        protected string $templateClass,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::WRITE, self::DELETE], true)
            && ($subject instanceof EntityFileInterface || $subject instanceof TemplateInterface);
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        $template = $subject instanceof TemplateInterface
            ? $subject
            : $this->em->getRepository($this->templateClass)->find($subject->getEntityId());
        if ($template === null) {
            return false;
        }

        $action = $attribute === self::READ ? 'SHOW' : 'EDIT';
        if ($template->getTenantId() === null) {
            return $this->security->isGranted('ROLE_HERMES_TEMPLATE_' . $action);
        }

        return $this->security->isGranted('ROLE_HERMES_PERSONALIZED_TEMPLATE_' . $action)
            && $this->multiTenantManager->isOwner($template);
    }
}
