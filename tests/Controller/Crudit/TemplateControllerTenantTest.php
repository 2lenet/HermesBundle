<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Contracts\TemplateRepositoryInterface;
use Lle\HermesBundle\Controller\Crudit\TemplateController;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit S3: copying or duplicating a template must not read the template of another tenant.
 * A global template (no tenant) is the one every tenant copies, it stays allowed.
 */
class TemplateControllerTenantTest extends TestCase
{
    private const int CURRENT_TENANT = 1;
    private const int OTHER_TENANT = 2;

    public function testCopyForTenantRefusesTheTemplateOfAnotherTenant(): void
    {
        $repository = $this->createMock(TemplateRepositoryInterface::class);
        $repository->expects($this->never())->method('duplicateTemplate');
        $controller = $this->newController($repository);

        try {
            $controller->copyForTenant($this->newTemplate(self::OTHER_TENANT), $this->newPostRequest());
        } catch (AccessDeniedException | NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testCopyForTenantStillCopiesAGlobalTemplate(): void
    {
        $repository = $this->createMock(TemplateRepositoryInterface::class);
        $repository->expects($this->once())->method('duplicateTemplate')->willReturn($this->newTemplate(null));
        $controller = $this->newController($repository);

        $controller->copyForTenant($this->newTemplate(null), $this->newPostRequest());
    }

    public function testDuplicateRefusesTheTemplateOfAnotherTenant(): void
    {
        $repository = $this->createMock(TemplateRepositoryInterface::class);
        $repository->method('findOneBy')->willReturn(null);
        $repository->expects($this->never())->method('duplicateTemplate');
        $controller = $this->newController($repository);

        try {
            $controller->duplicate($this->newPostRequest(), $this->newTemplate(self::OTHER_TENANT));
        } catch (AccessDeniedException | NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    private function newPostRequest(): Request
    {
        return new Request([], ['_token' => 'valid'], [], [], [], ['REQUEST_METHOD' => 'POST']);
    }

    private function newTemplate(?int $tenantId): Template
    {
        $template = new Template();
        $template->setCode('WELCOME')->setLibelle('Welcome');
        $template->setTenantId($tenantId);

        return $template;
    }

    private function newTenantEntity(): object
    {
        return new class (self::CURRENT_TENANT) {
            public function __construct(private readonly int $id)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
    }

    private function newTenantManager(): MultiTenantManager
    {
        $user = new class (self::CURRENT_TENANT) implements UserInterface, MultiTenantInterface {
            public function __construct(private readonly int $tenantId)
            {
            }

            public function getTenantId(): ?int
            {
                return $this->tenantId;
            }

            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'user';
            }
        };
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new MultiTenantManager(
            new ParameterBag(['lle_hermes.tenant_class' => $this->newTenantEntity()::class]),
            $security,
        );
    }

    private function newController(TemplateRepositoryInterface $templateRepository): TemplateController
    {
        $tenantRepository = $this->createStub(EntityRepository::class);
        $tenantRepository->method('find')->willReturn($this->newTenantEntity());
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($tenantRepository);

        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/template');
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $tokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $tokenManager->method('isTokenValid')->willReturn(true);
        $container->method('get')->willReturnMap([
            ['security.csrf.token_manager', $tokenManager],
            ['security.authorization_checker', $authorizationChecker],
            ['router', $router],
            ['request_stack', $requestStack],
        ]);

        $controller = new TemplateController(
            $this->createStub(TemplateCrudConfig::class),
            $em,
            $templateRepository,
            $this->createStub(TranslatorInterface::class),
            $this->newTenantManager(),
            Template::class,
        );
        $controller->setContainer($container);

        return $controller;
    }
}
