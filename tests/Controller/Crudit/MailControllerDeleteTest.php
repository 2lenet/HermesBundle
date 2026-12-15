<?php

declare(strict_types=1);

namespace App\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Contracts\DatasourceInterface;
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
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Crudit 1.23 sends the delete in POST with the CSRF token `crudit`. The mail delete leaves the token, the role on
 * the mail and Mail::canDelete() to the Crudit trait: the attachments go with the mail (MailAttachmentListener),
 * never when the delete is refused.
 */
class MailControllerDeleteTest extends TestCase
{
    private const string TOKEN = 'token';
    private const string INDEX_URL = '/mail';

    public function testTheDeleteRouteOnlyAcceptsPost(): void
    {
        $attributes = (new \ReflectionMethod(MailController::class, 'delete'))->getAttributes(Route::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(['POST'], $attributes[0]->newInstance()->methods);
    }

    public function testAnInvalidTokenRedirectsWithAMessageAndDeletesNothing(): void
    {
        $datasource = $this->createMock(DatasourceInterface::class);
        $datasource->method('get')->willReturn(new Mail());
        $datasource->expects($this->never())->method('delete');
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->newController($datasource, $session, false);

        $response = $controller->delete($this->newRequest($session));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::INDEX_URL, $response->getTargetUrl());
        $this->assertSame(['crudit.flash.error.csrf'], $session->getFlashBag()->get('danger'));
    }

    public function testAMailBeingSentIsNotDeleted(): void
    {
        $mail = (new Mail())->setStatus(Mail::STATUS_SENDING);
        $datasource = $this->createMock(DatasourceInterface::class);
        $datasource->method('get')->willReturn($mail);
        $datasource->expects($this->never())->method('delete');
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->newController($datasource, $session, true);

        $response = $controller->delete($this->newRequest($session));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(['crudit.flash.error.delete'], $session->getFlashBag()->get('danger'));
    }

    /**
     * The datasource gives nothing for an unknown mail or the mail of another tenant.
     */
    public function testAMailNotFoundIsNotDeleted(): void
    {
        $datasource = $this->createMock(DatasourceInterface::class);
        $datasource->method('get')->willReturn(null);
        $datasource->expects($this->never())->method('delete');
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->newController($datasource, $session, true);

        $response = $controller->delete($this->newRequest($session));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(['crudit.flash.error.resource_not_found'], $session->getFlashBag()->get('danger'));
    }

    public function testTheAttachmentOfAnotherTenantIsNotFound(): void
    {
        $datasource = $this->createStub(DatasourceInterface::class);
        $session = new Session(new MockArraySessionStorage());
        $controller = $this->newController($datasource, $session, true, false);
        $mail = $this->createMock(Mail::class);
        $mail->expects($this->never())->method('getPathOfAttachement');

        $this->expectException(NotFoundHttpException::class);
        $controller->showAttachement($mail, 'file.pdf');
    }

    private function newRequest(Session $session): Request
    {
        $request = new Request([], ['_token' => self::TOKEN], ['id' => 1]);
        $request->setMethod(Request::METHOD_POST);
        $request->setSession($session);

        return $request;
    }

    private function newController(
        DatasourceInterface $datasource,
        Session $session,
        bool $validToken,
        bool $owner = true,
    ): MailController {
        $config = $this->createStub(MailCrudConfig::class);
        $config->method('getDatasource')->willReturn($datasource);
        $config->method('getName')->willReturn('HERMES_MAIL');
        $config->method('getRootRoute')->willReturn('lle_hermes_crudit_mail');

        $tokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $tokenManager->method('isTokenValid')->willReturn($validToken);
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn(self::INDEX_URL);
        $requestStack = new RequestStack();
        $requestStack->push($this->newRequest($session));

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnMap([
            ['security.csrf.token_manager', $tokenManager],
            ['security.authorization_checker', $authorizationChecker],
            ['router', $router],
            ['request_stack', $requestStack],
        ]);

        $multiTenantManager = $this->createStub(MultiTenantManager::class);
        $multiTenantManager->method('isOwner')->willReturn($owner);

        $controller = new MailController(
            $config,
            $this->createStub(AttachmentService::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MailRepository::class),
            $this->createStub(MailCanceller::class),
            $this->createStub(MailResender::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(Sender::class),
            $multiTenantManager,
            $this->createStub(TypeTemplateRepository::class),
        );
        $controller->setContainer($container);

        return $controller;
    }
}
