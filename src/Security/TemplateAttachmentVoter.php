<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Contracts\TemplateInterface;
use Lle\HermesBundle\Service\MultiTenantManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Roles of the `attached_file` entity-file configuration (see LleHermesExtension::prepend()).
 *
 * Reading and deleting a file are asked with the template it is attached to, then with the file (EntityFile),
 * writing with the template only. Each verb has its own role, given to the users independently.
 *
 * The two template screens have their own roles: a global template (no tenant) is the business of the
 * ROLE_HERMES_TEMPLATE_ENTITYFILE_* roles, the template of a tenant the one of the
 * ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_* roles, and only for the tenant it belongs to.
 *
 * The attributes asked to entity-file-bundle have no `ROLE_` prefix on purpose: a role given as is to a user would be
 * granted by the role voter, without this voter and its tenant check.
 */
class TemplateAttachmentVoter extends Voter
{
    public const string READ = 'HERMES_TEMPLATE_ENTITYFILE_READ';
    public const string WRITE = 'HERMES_TEMPLATE_ENTITYFILE_WRITE';
    public const string DELETE = 'HERMES_TEMPLATE_ENTITYFILE_DELETE';

    private const array VERBS = [
        self::READ => 'READ',
        self::WRITE => 'WRITE',
        self::DELETE => 'DELETE',
    ];

    /**
     * @param class-string<TemplateInterface> $templateClass
     */
    public function __construct(
        protected EntityManagerInterface $em,
        protected Security $security,
        #[Autowire(param: 'lle_hermes.template_class')]
        protected string $templateClass,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return array_key_exists($attribute, self::VERBS);
    }

    protected function voteOnAttribute(
        string $attribute,
        mixed $subject,
        TokenInterface $token,
        ?Vote $vote = null
    ): bool {
        $template = $this->getTemplate($subject);
        if (!$template) {
            return false;
        }

        $verb = self::VERBS[$attribute];
        $tenantId = $template->getTenantId();
        if ($tenantId === null) {
            return $this->security->isGranted('ROLE_HERMES_TEMPLATE_ENTITYFILE_' . $verb);
        }

        if (!$this->security->isGranted('ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_' . $verb)) {
            return false;
        }

        $userTenantId = $this->getTenantId($token);

        // An administrator of the whole application (no tenant and the role ALL_TENANTS_ROLE) reaches every template.
        return $userTenantId === $tenantId
            || ($userTenantId === null && $this->security->isGranted(MultiTenantManager::ALL_TENANTS_ROLE));
    }

    protected function getTemplate(mixed $subject): ?TemplateInterface
    {
        if ($subject instanceof TemplateInterface) {
            return $subject;
        }
        if ($subject instanceof EntityFileInterface) {
            if ($subject->getConfigName() !== TemplateCrudConfig::ATTACHED_FILE_CONFIG) {
                return null;
            }

            $template = $this->em->getRepository($this->templateClass)->find($subject->getEntityId());

            return $template instanceof TemplateInterface ? $template : null;
        }

        return null;
    }

    protected function getTenantId(TokenInterface $token): ?int
    {
        $user = $token->getUser();

        return $user instanceof MultiTenantInterface ? $user->getTenantId() : null;
    }
}
