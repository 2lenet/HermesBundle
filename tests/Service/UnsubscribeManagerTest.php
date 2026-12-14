<?php

namespace App\Tests\Service;

use Lle\HermesBundle\Entity\TypeTemplate;
use Lle\HermesBundle\Repository\UnsubscribeEmailRepository;
use Lle\HermesBundle\Service\TokenSigner;
use Lle\HermesBundle\Service\UnsubscribeManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

class UnsubscribeManagerTest extends TestCase
{
    public function testTheTokenOfOldLinksStillWorks(): void
    {
        $manager = $this->getManager();
        $commercial = (new TypeTemplate())->setCode('COMMERCIAL');

        $this->assertTrue($manager->isTokenValid('recipient@2le.net', md5('recipient@2le.net' . 'secret')));
        $this->assertTrue(
            $manager->isTokenValid('recipient@2le.net', md5('recipient@2le.netCOMMERCIALsecret'), $commercial),
        );
    }

    public function testTheTokenOfNewLinksIsNotAnMd5OfTheEmailAndTheSecret(): void
    {
        $token = $this->getManager()->getToken('recipient@2le.net');

        $this->assertNotSame(md5('recipient@2le.net' . 'secret'), $token);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
    }

    public function testTheOldTokenIsRefusedAfterTheLegacyDay(): void
    {
        $signer = new TokenSigner(
            new ParameterBag([
                'lle_hermes.app_secret' => 'secret',
                'lle_hermes.tokens_legacy_md5_until' => '2027-01-31',
            ]),
            new MockClock('2027-02-01 08:00:00', date_default_timezone_get()),
        );
        $manager = new UnsubscribeManager(
            $this->createMock(UnsubscribeEmailRepository::class),
            new ParameterBag(['lle_hermes.app_secret' => 'secret']),
            $signer,
        );

        $this->assertFalse($manager->isTokenValid('recipient@2le.net', md5('recipient@2le.net' . 'secret')));
        $this->assertTrue($manager->isTokenValid('recipient@2le.net', $manager->getToken('recipient@2le.net')));
    }

    public function testTheTokenOfAnotherEmailIsRefused(): void
    {
        $manager = $this->getManager();

        $this->assertFalse(
            $manager->isTokenValid('other@2le.net', $manager->getToken('recipient@2le.net')),
        );
    }

    public function testTokenIsOnlyValidForItsType(): void
    {
        $commercial = (new TypeTemplate())->setCode('COMMERCIAL');
        $news = (new TypeTemplate())->setCode('NEWS');

        $manager = $this->getManager();
        $token = $manager->getToken('recipient@2le.net', $commercial);

        $this->assertTrue($manager->isTokenValid('recipient@2le.net', $token, $commercial));
        $this->assertFalse($manager->isTokenValid('recipient@2le.net', $token, $news));
        $this->assertFalse($manager->isTokenValid('recipient@2le.net', $token));
    }

    public function testCreateUnsubscriptionLowercasesEmail(): void
    {
        $typeTemplate = (new TypeTemplate())->setCode('COMMERCIAL');

        $unsubscription = $this->getManager()->createUnsubscription('Recipient@2LE.net', $typeTemplate);

        $this->assertSame('recipient@2le.net', $unsubscription->getEmail());
        $this->assertSame($typeTemplate, $unsubscription->getTypeTemplate());
    }

    protected function getManager(): UnsubscribeManager
    {
        return new UnsubscribeManager(
            $this->createMock(UnsubscribeEmailRepository::class),
            new ParameterBag(['lle_hermes.app_secret' => 'secret']),
        );
    }
}
