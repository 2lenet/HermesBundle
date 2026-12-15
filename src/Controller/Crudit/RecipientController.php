<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CruditBundle\Brick\BrickResponse\FlashBrickResponse;
use Lle\CruditBundle\Controller\AbstractCrudController;
use Lle\CruditBundle\Controller\TraitCrudController;
use Lle\HermesBundle\Crudit\Config\RecipientCrudConfig;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Service\MailResender;
use Lle\HermesBundle\Service\MultiTenantManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/recipient')]
class RecipientController extends AbstractCrudController
{
    use BatchResendFormTrait;
    use TraitCrudController {
        TraitCrudController::show as traitShow;
    }

    public function __construct(
        RecipientCrudConfig $config,
        protected EntityManagerInterface $em,
        protected MultiTenantManager $multiTenantManager,
        protected MailResender $mailResender,
        protected TranslatorInterface $translator,
    ) {
        $this->config = $config;
    }

    #[Route('/show/{id}')]
    public function show(Request $request, Recipient $recipient): Response
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_RECIPIENT_SHOW');

        if (!$this->multiTenantManager->isOwner($recipient)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.recipient');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        return $this->traitShow($request, $recipient);
    }

    #[Route('/resend/{id}', name: 'lle_hermes_crudit_recipient_resend', methods: ['POST'])]
    public function resend(Request $request, Recipient $recipient): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_HERMES_RECIPIENT_RESEND');

        if (!$this->isCsrfValid($request)) {
            return $this->redirectInvalidCsrf($request);
        }

        if (!$this->multiTenantManager->isOwner($recipient)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.recipient');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        $mail = $recipient->getMail() ?? $recipient->getCcMail();
        if (!$mail) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.no_mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        if (!$this->multiTenantManager->isOwner($mail)) {
            $this->addFlash(FlashBrickResponse::ERROR, 'flash.not_owner.mail');

            return $this->redirectToRoute($this->config->getRootRoute() . '_index');
        }

        if (!$this->mailResender->forceResend($recipient)) {
            $this->addFlash(
                FlashBrickResponse::ERROR,
                $this->translator->trans('flash.recipient_not_resendable', [], 'LleHermesBundle')
            );
        }

        return $this->redirectToRoute($this->config->getRootRoute() . '_index');
    }

    #[IsGranted('ROLE_HERMES_RECIPIENT_BATCH_RESEND')]
    #[Route('/batch-resend', name: 'lle_hermes_crudit_recipient_batch_resend', methods: ['POST'])]
    public function batchResend(Request $request): RedirectResponse
    {
        $selection = $this->readBatchResendForm($request);
        if ($selection === null) {
            return $this->redirectInvalidCsrf($request);
        }
        $ids = $selection['ids'];

        if ($selection['allPage']) {
            $recipients = $this->config->getDatasource()->list(
                $this->config->getDatasourceParams($request)->setLimit(0)
            );
        } else {
            $recipients = $this->em->getRepository(Recipient::class)->findBy(['id' => $ids]);
        }

        $owned = [];
        foreach ($recipients as $recipient) {
            $mail = $recipient->getMail() ?? $recipient->getCcMail();
            if ($mail && $this->multiTenantManager->isOwner($mail)) {
                $owned[] = $recipient;
            }
        }

        $nb = $this->mailResender->resendRecipients($owned);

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
