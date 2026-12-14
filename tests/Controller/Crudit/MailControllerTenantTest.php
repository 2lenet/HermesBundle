<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Builder\BrickBuilder;
use Lle\CruditBundle\Contracts\DatasourceInterface;
use Lle\HermesBundle\Contracts\MultiTenantInterface;
use Lle\HermesBundle\Controller\Crudit\MailController;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Repository\MailRepository;
use Lle\HermesBundle\Repository\TypeTemplateRepository;
use Lle\HermesBundle\Service\AttachmentService;
use Lle\HermesBundle\Service\MailCanceller;
use Lle\HermesBundle\Service\MailResender;
use Lle\HermesBundle\Service\MultiTenantManager;
use Lle\HermesBundle\Service\Sender;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit S3: a user of a tenant must not reach the mails of another tenant through the routes that load a mail by id.
 *
 * The role checker grants everything, as an application without voters does: only the tenant is under test.
 */
class MailControllerTenantTest extends TestCase
{
    private const int CURRENT_TENANT = 1;
    private const int OTHER_TENANT = 2;
    private const string FILE_NAME = 'report.txt';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/hermes-attachment-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/' . self::FILE_NAME, 'confidential');
    }

    protected function tearDown(): void
    {
        @unlink($this->directory . '/' . self::FILE_NAME);
        @rmdir($this->directory);
    }

    public function testAnAttachmentOfAnotherTenantIsNotServed(): void
    {
        $mail = $this->newMail(self::OTHER_TENANT);
        $controller = $this->newController($this->createStub(DatasourceInterface::class));

        try {
            $response = $controller->showAttachement($mail, self::FILE_NAME);
        } catch (AccessDeniedException | NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertNotInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testAnAttachmentOfTheTenantIsServed(): void
    {
        $mail = $this->newMail(self::CURRENT_TENANT);
        $controller = $this->newController($this->createStub(DatasourceInterface::class));

        $response = $controller->showAttachement($mail, self::FILE_NAME);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testEditingAMailOfAnotherTenantIsRefusedBeforeTheFormIsBuilt(): void
    {
        $datasource = $this->createStub(DatasourceInterface::class);
        $datasource->method('get')->willReturn($this->newMail(self::OTHER_TENANT));
        $controller = $this->newController($datasource);
        $request = new Request([], [], ['id' => 1]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        try {
            $response = $controller->edit($request, 1);
        } catch (AccessDeniedException | NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    private function newMail(int $tenantId): Mail
    {
        $mail = (new Mail())->setStatus(Mail::STATUS_DRAFT);
        $mail->setTenantId($tenantId);
        $mail->setAttachement([['name' => self::FILE_NAME, 'path' => $this->directory . '/']]);

        return $mail;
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

        return new MultiTenantManager(new ParameterBag(['lle_hermes.tenant_class' => \stdClass::class]), $security);
    }

    private function newController(DatasourceInterface $datasource): MailController
    {
        $config = $this->createStub(MailCrudConfig::class);
        $config->method('getDatasource')->willReturn($datasource);
        $config->method('getName')->willReturn('HERMES_MAIL');
        $config->method('getRootRoute')->willReturn('lle_hermes_crudit_mail');

        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/mail');
        $requestStack = new RequestStack();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(
            static fn (string $id) => match ($id) {
                'security.authorization_checker' => $authorizationChecker,
                'router' => $router,
                'request_stack' => $requestStack,
                BrickBuilder::class => throw new \LogicException('The form of a mail of another tenant was built'),
                default => null,
            },
        );

        $controller = new MailController(
            $config,
            $this->createStub(AttachmentService::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MailRepository::class),
            $this->createStub(MailCanceller::class),
            $this->createStub(MailResender::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(Sender::class),
            $this->newTenantManager(),
            $this->createStub(TypeTemplateRepository::class),
        );
        $controller->setContainer($container);

        return $controller;
    }
}
