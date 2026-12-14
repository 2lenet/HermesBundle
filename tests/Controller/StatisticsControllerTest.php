<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Controller\StatisticsController;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Repository\LinkOpeningRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Audit S1 and S5: the public tracking route must not be a way to read the URL of any link, nor an open redirect.
 */
class StatisticsControllerTest extends TestCase
{
    private const string PRIVATE_URL = 'https://app.example.test/public/checkin/fr/1/0123456789abcdef/';

    public function testAMissingRecipientNeverRedirectsToAnExternalFallback(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em);
        $request = new Request(['fallback' => 'https://evil.example/phish']);

        try {
            $response = $controller->statistics($request, null, null);
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertStringNotContainsString('evil.example', $response->getTargetUrl());
    }

    public function testALinkOfAnotherMailIsNotFollowedForTheRecipient(): void
    {
        $recipientMail = new Mail();
        $otherMail = new Mail();
        $recipient = (new Recipient())->setMail($recipientMail);
        $link = (new Link())->setMail($otherMail)->setUrl(self::PRIVATE_URL);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');
        $controller = new StatisticsController($em);

        $this->expectException(NotFoundHttpException::class);

        $controller->statistics(new Request(), $recipient, $link);
    }

    public function testALinkOfTheMailOfTheRecipientIsStillFollowed(): void
    {
        $mail = new Mail();
        $recipient = (new Recipient())->setMail($mail);
        $link = (new Link())->setMail($mail)->setUrl(self::PRIVATE_URL);

        $controller = new StatisticsController($this->newEntityManager());

        $response = $controller->statistics(new Request(), $recipient, $link);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    public function testALinkOfTheMailOfACcRecipientIsStillFollowed(): void
    {
        $mail = new Mail();
        $recipient = (new Recipient())->setCcMail($mail);
        $link = (new Link())->setMail($mail)->setUrl(self::PRIVATE_URL);

        $controller = new StatisticsController($this->newEntityManager());

        $response = $controller->statistics(new Request(), $recipient, $link);

        $this->assertSame(self::PRIVATE_URL, $response->getTargetUrl());
    }

    private function newEntityManager(): EntityManagerInterface
    {
        $repository = $this->createStub(LinkOpeningRepository::class);
        $repository->method('findByLinkAndRecipient')->willReturn(null);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return $em;
    }
}
