<?php

namespace Lle\HermesBundle\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class ConsentTokenManager
{
    private const PURPOSE = 'consent';
    private const PURPOSE_CONFIRM = 'consent_confirm';

    protected readonly TokenSigner $tokenSigner;

    public function __construct(ParameterBagInterface $parameters, ?TokenSigner $tokenSigner = null)
    {
        $this->tokenSigner = $tokenSigner ?? new TokenSigner($parameters);
    }

    public function getToken(string $email): string
    {
        return $this->tokenSigner->sign(self::PURPOSE, $email);
    }

    public function isTokenValid(string $email, string $token): bool
    {
        return $this->tokenSigner->isValid($token, $email, self::PURPOSE, $email);
    }

    public function getConfirmToken(string $email, bool $value): string
    {
        return $this->tokenSigner->sign(self::PURPOSE_CONFIRM, $email, $value ? '1' : '0');
    }

    public function isConfirmTokenValid(string $email, bool $value, string $token): bool
    {
        return $this->tokenSigner->isValid(
            $token,
            $email . ($value ? '1' : '0'),
            self::PURPOSE_CONFIRM,
            $email,
            $value ? '1' : '0',
        );
    }
}
