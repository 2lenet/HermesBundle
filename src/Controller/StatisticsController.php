<?php

namespace Lle\HermesBundle\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\LinkOpening;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Service\TrackingUrlSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class StatisticsController extends AbstractController
{
    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly TrackingUrlSigner $trackingUrlSigner,
    ) {
    }

    /**
     * Public route, written in the mails: the signature is the only thing that proves the URL comes from a mail, and
     * the link must belong to the mail of the recipient. Any other request is a 404, which tells nothing about the
     * ids that exist.
     *
     * The redirection goes to the URL stored for the link. When the recipient or the link no longer exists (purged
     * mail), it goes to the `fallback` of the URL, but only if the signature covers it: an unsigned `fallback` is
     * never followed (open redirect).
     */
    #[Route('/statistics/{recipient}/{link}', name: 'statistics', methods: ['GET'])]
    public function statistics(Request $request, ?Recipient $recipient = null, ?Link $link = null): RedirectResponse
    {
        $signature = $request->query->get(TrackingUrlSigner::PARAMETER);
        $fallback = $request->query->get('fallback');
        $target = is_string($fallback) ? $fallback : '';

        if (!$recipient || !$link) {
            $recipientId = $request->attributes->get('recipient');
            $linkId = $request->attributes->get('link');
            if (
                is_string($signature)
                && $target !== ''
                && $this->isWebUrl($target)
                && is_scalar($recipientId) && ctype_digit((string)$recipientId)
                && is_scalar($linkId) && ctype_digit((string)$linkId)
                && $this->trackingUrlSigner->isLinkSignatureValid((int)$recipientId, (int)$linkId, $signature, $target)
            ) {
                return new RedirectResponse($target);
            }

            throw $this->createNotFoundException();
        }

        $mail = $recipient->getMail() ?? $recipient->getCcMail();
        if ($mail === null || $link->getMail() !== $mail) {
            throw $this->createNotFoundException();
        }

        if ($signature === null) {
            $isAllowed = $this->trackingUrlSigner->acceptsUnsignedUrls();
            if ($isAllowed) {
                $this->trackingUrlSigner->reportUnsignedUrl();
            }
        } else {
            $isAllowed = $this->trackingUrlSigner->isLinkSignatureValid(
                (int)$recipient->getId(),
                (int)$link->getId(),
                $signature,
                $target,
            );
        }
        if (!$isAllowed) {
            throw $this->createNotFoundException();
        }

        $linkOpeningRepository = $this->em->getRepository(LinkOpening::class);
        $linkOpening = $linkOpeningRepository->findByLinkAndRecipient($link, $recipient);

        if ($linkOpening === null) {
            $linkOpening = new LinkOpening();
            $linkOpening->setRecipient($recipient);
            $linkOpening->setLink($link);
            $linkOpening->setNbOpenings(1);
            $linkOpening->setCreatedAt(new DateTime());
        } else {
            $nbOpenings = $linkOpening->getNbOpenings() + 1;
            $linkOpening->setNbOpenings($nbOpenings);
            $linkOpening->setUpdatedAt(new DateTime());
        }

        $this->em->persist($linkOpening);
        $this->em->flush();

        return new RedirectResponse((string)$link->getUrl());
    }

    private function isWebUrl(string $url): bool
    {
        return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
