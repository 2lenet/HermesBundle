<?php

namespace Lle\HermesBundle\Service;

use DateTime;
use Lle\HermesBundle\Entity\TypeTemplate;
use Lle\HermesBundle\Entity\UnsubscribeEmail;
use Lle\HermesBundle\Repository\UnsubscribeEmailRepository;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class UnsubscribeManager
{
    private const PURPOSE = 'unsubscribe';

    protected readonly TokenSigner $tokenSigner;

    public function __construct(
        protected readonly UnsubscribeEmailRepository $unsubscribeEmailRepository,
        ParameterBagInterface $parameters,
        ?TokenSigner $tokenSigner = null,
    ) {
        $this->tokenSigner = $tokenSigner ?? new TokenSigner($parameters);
    }

    /**
     * The type is signed in the token so that it can't be changed in the link.
     * The links sent before the HMAC (md5 of the email, the type and the secret) are still accepted, see TokenSigner.
     */
    public function getToken(string $email, ?TypeTemplate $typeTemplate = null): string
    {
        return $this->tokenSigner->sign(self::PURPOSE, $email, $typeTemplate?->getCode() ?? '');
    }

    public function isTokenValid(string $email, string $token, ?TypeTemplate $typeTemplate = null): bool
    {
        $type = $typeTemplate?->getCode() ?? '';

        return $this->tokenSigner->isValid($token, $email . $type, self::PURPOSE, $email, $type);
    }

    public function createUnsubscription(string $email, ?TypeTemplate $typeTemplate = null): UnsubscribeEmail
    {
        $unsubscription = new UnsubscribeEmail();
        $unsubscription->setEmail(strtolower($email))
            ->setUnsubscribeDate(new DateTime())
            ->setTypeTemplate($typeTemplate);

        return $unsubscription;
    }

    public function isAlreadyUnsubscribed(string $email): bool
    {
        return $this->unsubscribeEmailRepository->findGlobalByEmail($email) !== null;
    }
}
