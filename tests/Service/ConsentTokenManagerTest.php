<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Service;

use Lle\HermesBundle\Service\ConsentTokenManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

class ConsentTokenManagerTest extends TestCase
{
    public function testTheTokenOfTheEmailIsValidForThisEmailOnly(): void
    {
        $manager = $this->newManager();
        $token = $manager->getToken('a@2le.net');

        $this->assertTrue($manager->isTokenValid('a@2le.net', $token));
        $this->assertFalse($manager->isTokenValid('b@2le.net', $token));
    }

    public function testTheConfirmationTokenIsValidForItsValueOnly(): void
    {
        $manager = $this->newManager();
        $accept = $manager->getConfirmToken('a@2le.net', true);

        $this->assertTrue($manager->isConfirmTokenValid('a@2le.net', true, $accept));
        $this->assertFalse($manager->isConfirmTokenValid('a@2le.net', false, $accept));
        $this->assertFalse($manager->isConfirmTokenValid('b@2le.net', true, $accept));
    }

    public function testTheTokenOfTheEmailCannotConfirmAConsent(): void
    {
        $manager = $this->newManager();

        $this->assertFalse($manager->isConfirmTokenValid('a@2le.net', true, $manager->getToken('a@2le.net')));
        $this->assertFalse($manager->isTokenValid('a@2le.net', $manager->getConfirmToken('a@2le.net', true)));
    }

    public function testTheTokensOfOldLinksStillWork(): void
    {
        $manager = $this->newManager();

        $this->assertTrue($manager->isTokenValid('a@2le.net', md5('a@2le.net' . 'secret')));
        $this->assertTrue($manager->isConfirmTokenValid('a@2le.net', true, md5('a@2le.net' . '1' . 'secret')));
        $this->assertTrue($manager->isConfirmTokenValid('a@2le.net', false, md5('a@2le.net' . '0' . 'secret')));
    }

    public function testTheNewTokensAreNotMd5(): void
    {
        $manager = $this->newManager();

        $this->assertNotSame(md5('a@2le.net' . 'secret'), $manager->getToken('a@2le.net'));
        $this->assertNotSame(md5('a@2le.net' . '1' . 'secret'), $manager->getConfirmToken('a@2le.net', true));
    }

    private function newManager(): ConsentTokenManager
    {
        return new ConsentTokenManager(new ParameterBag(['lle_hermes.app_secret' => 'secret']));
    }
}
