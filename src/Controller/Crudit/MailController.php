<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Brick\BrickResponse\FlashBrickResponse;
use Lle\CruditBundle\Controller\AbstractCrudController;
use Lle\CruditBundle\Controller\TraitCrudController;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Repository\MailRepository;
use Lle\HermesBundle\Repository\TypeTemplateRepository;
use Lle\HermesBundle\Service\AttachmentService;
use Lle\HermesBundle\Service\MailCanceller;
use Lle\HermesBundle\Service\MailResender;
use Lle\HermesBundle\Service\MultiTenantManager;
use Lle\HermesBundle\Service\Sender;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/mail')]
class MailController extends AbstractCrudController
{
    use BatchResendFormTrait;
    use TraitCrudController {
        TraitCrudController::show as traitShow;
        TraitCrudController::edit as traitEdit;
        TraitCrudController::delete as traitDelete;
    }

    public function __construct(
        MailCrudConfig $config,
        protected AttachmentService $attachmentService,
        protected EntityManagerInterface $em,
        protected MailRepository $mailRepository,
        protected MailCanceller $mailCanceller,
        protected MailResender $mailResender,
        protected TranslatorInterface $translator,
        protected Sender $sender,
        protected MultiTenantManager $multiTenantManager,
        protected TypeTemplateRepository $typeTemplateRepository,
    ) {
        $this->config = $config;
    }

    #[Route('/dashboard', name: 'lle_hermes_dashboard', methods: ['GET'])]
    public function dashboard(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_DASHBOARD');

        $number = $request->query->getInt('number', 30);
        $page = $request->query->getInt('page', 1);

        $tenantId = null;
        if ($this->multiTenantManager->isMultiTenantEnabled()) {
            $tenantId = $this->multiTenantManager->getTenantId();
        }

        $typeTemplates = $this->typeTemplateRepository->findWithMails($tenantId);
        $typeId = $request->query->getInt('type');
        $currentType = null;
        foreach ($typeTemplates as $typeTemplate) {
            if ($typeTemplate->getId() === $typeId) {
                $currentType = $typeTemplate;
                break;
            }
        }

        $mails = $this->mailRepository->getDashboardMails($page, $number, $tenantId, $currentType);

        $total = count($mails);
        $from = $number * ($page - 1) + 1;
        $to = min($number * $page, $total);
        $totalPages = intdiv($total, $number) + ($total % $number > 0 ? 1 : 0);

        return $this->render('@LleHermes/Dashboard/dashboard.html.twig', [
            'mails' => $mails,
            'total' => $total,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'total_pages' => $totalPages,
            'type_templates' => $typeTemplates,
            'has_type_templates' => $this->typeTemplateRepository->count([]) > 0,
            'current_type' => $currentType,
        ]);
    }

    #[Route('/send/{id}', name: 'lle_hermes_crudit_mail_send', methods: ['POST'])]
    public function send(Request $request, Mail $mail): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_MAIL_SEND');

        if (!$this->isCsrfValid($request)) {
            return $this->redirectInvalidCsrf($request);
        }

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }
        $mail->setStatus(Mail::STATUS_SENDING);
        $this->em->flush();
        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }

    #[Route('/show/{id}/{file}', name: 'lle_hermes_crudit_mail_show_attachement', methods: ['GET'])]
    public function showAttachement(Mail $mail, string $file): ?BinaryFileResponse
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_MAIL_SHOW');

        // a 404, like a mail that does not exist: nothing tells that the mail of another tenant is there
        if (!$this->multiTenantManager->isOwner($mail)) {
            throw $this->createNotFoundException();
        }

        $path = $mail->getPathOfAttachement($file);
        if (!$path) {
            return null;
        }

        return new BinaryFileResponse($path);
    }

    /**
     * @param int|string $id
     */
    #[Route('/edit/{id}')]
    public function edit(Request $request, $id): Response
    {
        $mail = $this->getResource($request, false);
        if ($mail instanceof Mail && !$this->multiTenantManager->isOwner($mail)) {
            $this->denyAccessUnlessGranted('ROLE_' . $this->config->getName() . '_EDIT');
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        return $this->traitEdit($request, $id);
    }

    #[Route('/show/{id}')]
    public function show(Request $request, Mail $mail): Response
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_MAIL_SHOW');

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        return $this->traitShow($request, $mail);
    }

    #[Route('/delete/{id}', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_MAIL_DELETE');

        /** @var Mail $mail */
        $mail = $this->getResource($request, false);

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        // traitDelete() checks the token, the role on the mail and Mail::canDelete(); the attachments go with the
        // mail (MailAttachmentListener), never when the delete is refused
        return $this->traitDelete($request);
    }

    #[Route('/send_testmail/{id}', name: 'lle_hermes_crudit_mail_send_testmail', methods: ['POST'])]
    public function sendTestMail(Mail $mail, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_MAIL_SENDTESTMAIL');

        if (!$this->isCsrfValid($request)) {
            return $this->redirectInvalidCsrf($request);
        }

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        $email = $request->request->get('email');
        if (!is_string($email) || $email === '') {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.no_email');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        $recipient = new Recipient();
        $recipient
            ->setMail($mail)
            ->setToEmail($email)
            ->setToName('TEST')
            ->setData(['toEmail' => $email, 'toName' => 'TEST'])
            ->setStatus(Recipient::STATUS_SENDING)
            ->setTest(true);

        $this->em->persist($recipient);
        $this->em->flush();

        $nb = $this->sender->sendRecipient($recipient);

        $this->em->flush();

        $message = $this->translator->trans('flash.mail_sent', ['%nb%' => $nb, '%nbTotal%' => 1], 'LleHermesBundle');
        $this->addFlash(FlashBrickResponse::SUCCESS, $message);

        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }

    #[IsGranted('ROLE_HERMES_MAIL_CANCEL')]
    #[Route('/cancel/{id}', methods: ['POST'])]
    public function cancel(Request $request, Mail $mail): Response
    {
        if (!$this->isCsrfValid($request)) {
            return $this->redirectInvalidCsrf($request);
        }

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        $this->mailCanceller->cancel($mail);

        $message = $this->translator->trans('flash.mail_cancelled', [], 'LleHermesBundle');
        $this->addFlash(FlashBrickResponse::SUCCESS, $message);

        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }

    #[IsGranted('ROLE_HERMES_MAIL_RESEND')]
    #[Route('/resend/{id}', name: 'lle_hermes_crudit_mail_resend', methods: ['POST'])]
    public function resend(Request $request, Mail $mail): RedirectResponse
    {
        if (!$this->isCsrfValid($request)) {
            return $this->redirectInvalidCsrf($request);
        }

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        $nb = $this->mailResender->resend($mail);

        if ($nb === 0) {
            $this->addFlash('warning', $this->translator->trans('flash.no_recipient_to_resend', [], 'LleHermesBundle'));
        } else {
            $this->addFlash(
                FlashBrickResponse::SUCCESS,
                $this->translator->trans('flash.mail_resent', ['%nb%' => $nb], 'LleHermesBundle')
            );
        }

        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }

    #[IsGranted('ROLE_HERMES_MAIL_BATCH_RESEND')]
    #[Route('/batch-resend', name: 'lle_hermes_crudit_mail_batch_resend', methods: ['POST'])]
    public function batchResend(Request $request): RedirectResponse
    {
        $selection = $this->readBatchResendForm($request);
        if ($selection === null) {
            return $this->redirectInvalidCsrf($request);
        }
        $ids = $selection['ids'];

        if ($selection['allPage']) {
            $mails = $this->config->getDatasource()->list(
                $this->config->getDatasourceParams($request)->setLimit(0)
            );
        } else {
            $mails = $this->mailRepository->findBy(['id' => $ids]);
        }

        $nb = 0;
        foreach ($mails as $mail) {
            if (!$this->multiTenantManager->isOwner($mail)) {
                continue;
            }
            $nb += $this->mailResender->resend($mail);
        }

        if ($nb === 0) {
            $this->addFlash('warning', $this->translator->trans('flash.no_recipient_to_resend', [], 'LleHermesBundle'));
        } else {
            $this->addFlash(
                FlashBrickResponse::SUCCESS,
                $this->translator->trans('flash.mail_resent', ['%nb%' => $nb], 'LleHermesBundle')
            );
        }

        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }
}
