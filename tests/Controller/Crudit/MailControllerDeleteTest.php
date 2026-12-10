<?php

declare(strict_types=1);

namespace App\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Controller\Crudit\MailController;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Repository\MailRepository;
use Lle\HermesBundle\Repository\TypeTemplateRepository;
use Lle\HermesBundle\Service\AttachmentService;
use Lle\HermesBundle\Service\MailCanceller;
use Lle\HermesBundle\Service\MailResender;
use Lle\HermesBundle\Service\MultiTenantManager;
use Lle\HermesBundle\Service\Sender;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Crudit 1.23 sends the delete in POST with the CSRF token `crudit`. The delete of the mails has its own route
 * and removes the attachments before calling the trait: the token must be checked first.
 */
class MailControllerDeleteTest extends TestCase
{
    private const string FORGED_TOKEN = 'forged';

    public function testTheDeleteRouteOnlyAcceptsPost(): void
    {
        $attributes = (new \ReflectionMethod(MailController::class, 'delete'))->getAttributes(Route::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(['POST'], $attributes[0]->newInstance()->methods);
    }

    public function testAnInvalidTokenDeletesNothing(): void
    {
        $attachmentService = $this->createMock(AttachmentService::class);
        $attachmentService->expects($this->never())->method('deleteAttachements');
        $controller = $this->newController($attachmentService);
        $request = new Request([], ['_token' => self::FORGED_TOKEN], ['id' => 1]);
        $request->setMethod(Request::METHOD_POST);

        $this->expectException(AccessDeniedException::class);

        $controller->delete($request);
    }

    private function newController(AttachmentService $attachmentService): MailController
    {
        $tokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $tokenManager->method('isTokenValid')->willReturn(false);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnMap([['security.csrf.token_manager', $tokenManager]]);

        $controller = new MailController(
            $this->createStub(MailCrudConfig::class),
            $attachmentService,
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MailRepository::class),
            $this->createStub(MailCanceller::class),
            $this->createStub(MailResender::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(Sender::class),
            $this->createStub(MultiTenantManager::class),
            $this->createStub(TypeTemplateRepository::class),
        );
        $controller->setContainer($container);

        return $controller;
    }
}
