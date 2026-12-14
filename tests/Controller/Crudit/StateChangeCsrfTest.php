<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\HermesBundle\Contracts\TemplateRepositoryInterface;
use Lle\HermesBundle\Controller\ConsentController;
use Lle\HermesBundle\Controller\Crudit\MailController;
use Lle\HermesBundle\Controller\Crudit\RecipientController;
use Lle\HermesBundle\Controller\Crudit\TemplateController;
use Lle\HermesBundle\Controller\UnsubscribeController;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Crudit\Config\RecipientCrudConfig;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Repository\MailRepository;
use Lle\HermesBundle\Repository\TypeTemplateRepository;
use Lle\HermesBundle\Service\AttachmentService;
use Lle\HermesBundle\Service\MailCanceller;
use Lle\HermesBundle\Service\MailResender;
use Lle\HermesBundle\Service\MultiTenantManager;
use Lle\HermesBundle\Service\Sender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit S7: what changes data is not reachable by a GET (a link, an image, a prefetch), and the back office ones check
 * the CSRF token `crudit` that Crudit sends with its POST actions.
 */
class StateChangeCsrfTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function stateChangingRoutes(): iterable
    {
        yield 'mail send' => [MailController::class, 'send'];
        yield 'mail send test' => [MailController::class, 'sendTestMail'];
        yield 'mail cancel' => [MailController::class, 'cancel'];
        yield 'mail resend' => [MailController::class, 'resend'];
        yield 'mail batch resend' => [MailController::class, 'batchResend'];
        yield 'recipient resend' => [RecipientController::class, 'resend'];
        yield 'recipient batch resend' => [RecipientController::class, 'batchResend'];
        yield 'template duplicate' => [TemplateController::class, 'duplicate'];
        yield 'template copy for tenant' => [TemplateController::class, 'copyForTenant'];
        yield 'unsubscription' => [UnsubscribeController::class, 'confirmUnsubscribtion'];
        yield 'consent' => [ConsentController::class, 'confirm'];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('stateChangingRoutes')]
    public function testTheRouteOnlyAcceptsPost(string $class, string $method): void
    {
        $attributes = (new \ReflectionMethod($class, $method))->getAttributes(Route::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(['POST'], $attributes[0]->newInstance()->methods);
    }

    public function testASentMailNeedsTheToken(): void
    {
        $canceller = $this->createMock(MailCanceller::class);
        $canceller->expects($this->never())->method('cancel');
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->never())->method('resend');
        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('sendRecipient');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $controller = $this->newMailController($canceller, $resender, $sender, $em, false);
        $mail = (new Mail())->setStatus(Mail::STATUS_DRAFT);

        foreach (
            [
            $controller->send($this->newRequest(), $mail),
            $controller->cancel($this->newRequest(), $mail),
            $controller->resend($this->newRequest(), $mail),
            $controller->sendTestMail($mail, $this->newRequest(['email' => 'test@2le.net'])),
            ] as $response
        ) {
            $this->assertInstanceOf(RedirectResponse::class, $response);
        }
        $this->assertSame(Mail::STATUS_DRAFT, $mail->getStatus());
    }

    public function testAMailActionWithTheTokenIsDone(): void
    {
        $canceller = $this->createMock(MailCanceller::class);
        $canceller->expects($this->once())->method('cancel');
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->once())->method('resend')->willReturn(1);
        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('sendRecipient')->willReturn(1);
        $controller = $this->newMailController(
            $canceller,
            $resender,
            $sender,
            $this->createStub(EntityManagerInterface::class),
            true,
        );
        $mail = (new Mail())->setStatus(Mail::STATUS_DRAFT);

        $controller->send($this->newRequest(), $mail);
        $controller->cancel($this->newRequest(), $mail);
        $controller->resend($this->newRequest(), $mail);
        $controller->sendTestMail($mail, $this->newRequest(['email' => 'test@2le.net']));

        $this->assertSame(Mail::STATUS_SENDING, $mail->getStatus());
    }

    public function testTheTestMailAddressIsReadFromTheBodyNotTheUrl(): void
    {
        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('sendRecipient');
        $controller = $this->newMailController(
            $this->createStub(MailCanceller::class),
            $this->createStub(MailResender::class),
            $sender,
            $this->createStub(EntityManagerInterface::class),
            true,
        );
        $request = new Request(['email' => 'test@2le.net'], ['_token' => 'valid']);

        $controller->sendTestMail(new Mail(), $request);
    }

    public function testARecipientResendNeedsTheToken(): void
    {
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->never())->method('forceResend');
        $controller = $this->newRecipientController($resender, false);

        $response = $controller->resend($this->newRequest(), (new Recipient())->setMail(new Mail()));

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testARecipientResendWithTheTokenIsDone(): void
    {
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->once())->method('forceResend')->willReturn(true);
        $controller = $this->newRecipientController($resender, true);

        $controller->resend($this->newRequest(), (new Recipient())->setMail(new Mail()));
    }

    public function testATemplateCopyNeedsTheToken(): void
    {
        $repository = $this->createMock(TemplateRepositoryInterface::class);
        $repository->expects($this->never())->method('duplicateTemplate');
        $repository->expects($this->never())->method('findOneBy');
        $controller = $this->newTemplateController($repository, false);
        $template = (new Template())->setCode('WELCOME')->setLibelle('Welcome');

        $this->assertInstanceOf(RedirectResponse::class, $controller->duplicate($this->newRequest(), $template));
        $this->assertInstanceOf(RedirectResponse::class, $controller->copyForTenant($template, $this->newRequest()));
    }

    public function testBatchResendOfMailsNeedsTheTokenOfTheForm(): void
    {
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->never())->method('resend');

        $controller = $this->newMailController(
            $this->createStub(MailCanceller::class),
            $resender,
            $this->createStub(Sender::class),
            $this->createStub(EntityManagerInterface::class),
            true,
        );

        $response = $controller->batchResend($this->newBatchRequest('1,2', 'wrong'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testBatchResendOfMailsWithTheTokenOfTheFormIsDone(): void
    {
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->exactly(2))->method('resend')->willReturn(1);
        $repository = $this->createStub(MailRepository::class);
        $repository->method('findBy')->willReturn([new Mail(), new Mail()]);

        $controller = $this->newMailController(
            $this->createStub(MailCanceller::class),
            $resender,
            $this->createStub(Sender::class),
            $this->createStub(EntityManagerInterface::class),
            true,
            $repository,
        );

        $controller->batchResend($this->newBatchRequest('1,2', 'valid'));
    }

    public function testTheBatchSelectionIsOnlyReadFromThePostedForm(): void
    {
        $resender = $this->createMock(MailResender::class);
        $resender->expects($this->never())->method('resend');

        $controller = $this->newMailController(
            $this->createStub(MailCanceller::class),
            $resender,
            $this->createStub(Sender::class),
            $this->createStub(EntityManagerInterface::class),
            true,
        );

        // the old URL: ids in the query string, no form
        $controller->batchResend(new Request(['ids' => '1,2'], [], [], [], [], ['REQUEST_METHOD' => 'POST']));
    }

    /**
     * @param array<string, string> $body
     */
    private function newRequest(array $body = []): Request
    {
        $request = new Request([], $body + ['_token' => 'valid'], [], [], [], ['REQUEST_METHOD' => 'POST']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function newBatchRequest(string $ids, string $token): Request
    {
        $request = new Request(
            [],
            ['lle_hermes_batch_resend' => ['ids' => $ids, 'all_page' => '0', '_token' => $token]],
            [],
            [],
            [],
            ['REQUEST_METHOD' => 'POST'],
        );
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function newContainer(bool $validToken): ContainerInterface
    {
        $tokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $tokenManager->method('isTokenValid')->willReturnCallback(
            static fn (CsrfToken $token): bool => $token->getValue() === 'valid' ? $validToken : false,
        );
        $formTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $formTokenManager->method('isTokenValid')->willReturnCallback(
            static fn (CsrfToken $token): bool => $token->getValue() === 'valid' && $validToken,
        );
        $formFactory = Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new CsrfExtension($formTokenManager))
            ->getFormFactory();

        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/index');
        $requestStack = new RequestStack();
        $requestStack->push($this->newRequest());

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnMap([
            ['security.csrf.token_manager', $tokenManager],
            ['security.authorization_checker', $authorizationChecker],
            ['router', $router],
            ['request_stack', $requestStack],
            ['form.factory', $formFactory],
        ]);

        return $container;
    }

    private function newMultiTenantManager(): MultiTenantManager
    {
        $manager = $this->createStub(MultiTenantManager::class);
        $manager->method('isOwner')->willReturn(true);

        return $manager;
    }

    private function newMailController(
        MailCanceller $canceller,
        MailResender $resender,
        Sender $sender,
        EntityManagerInterface $em,
        bool $validToken,
        ?MailRepository $mailRepository = null,
    ): MailController {
        $config = $this->createStub(MailCrudConfig::class);
        $config->method('getName')->willReturn('HERMES_MAIL');
        $config->method('getRootRoute')->willReturn('lle_hermes_crudit_mail');

        $controller = new MailController(
            $config,
            $this->createStub(AttachmentService::class),
            $em,
            $mailRepository ?? $this->createStub(MailRepository::class),
            $canceller,
            $resender,
            $this->createStub(TranslatorInterface::class),
            $sender,
            $this->newMultiTenantManager(),
            $this->createStub(TypeTemplateRepository::class),
        );
        $controller->setContainer($this->newContainer($validToken));

        return $controller;
    }

    private function newRecipientController(MailResender $resender, bool $validToken): RecipientController
    {
        $config = $this->createStub(RecipientCrudConfig::class);
        $config->method('getName')->willReturn('HERMES_RECIPIENT');
        $config->method('getRootRoute')->willReturn('lle_hermes_crudit_recipient');

        $controller = new RecipientController(
            $config,
            $this->createStub(EntityManagerInterface::class),
            $this->newMultiTenantManager(),
            $resender,
            $this->createStub(TranslatorInterface::class),
        );
        $controller->setContainer($this->newContainer($validToken));

        return $controller;
    }

    private function newTemplateController(
        TemplateRepositoryInterface $repository,
        bool $validToken,
    ): TemplateController {
        $config = $this->createStub(TemplateCrudConfig::class);
        $config->method('getName')->willReturn('HERMES_TEMPLATE');
        $config->method('getRootRoute')->willReturn('lle_hermes_crudit_template');

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(EntityRepository::class));

        $controller = new TemplateController(
            $config,
            $em,
            $repository,
            $this->createStub(TranslatorInterface::class),
            $this->newMultiTenantManager(),
            Template::class,
        );
        $controller->setContainer($this->newContainer($validToken));

        return $controller;
    }
}
