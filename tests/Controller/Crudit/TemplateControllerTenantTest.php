<?php

declare(strict_types=1);

namespace App\Tests\Controller\Crudit;

use Doctrine\ORM\EntityManagerInterface;
use Lle\HermesBundle\Contracts\TemplateRepositoryInterface;
use Lle\HermesBundle\Controller\Crudit\TemplateController;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Service\MultiTenantManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Only the shared templates can be copied: the copy would otherwise give the template of another tenant.
 */
class TemplateControllerTenantTest extends TestCase
{
    private const int TENANT_ID = 2;

    public function testTheTemplateOfATenantIsNotDuplicated(): void
    {
        $controller = $this->newController();
        $template = (new Template())->setTenantId(self::TENANT_ID);

        $this->expectException(NotFoundHttpException::class);
        $controller->duplicate($template);
    }

    public function testTheTemplateOfATenantIsNotCopiedForAnother(): void
    {
        $controller = $this->newController();
        $template = (new Template())->setTenantId(self::TENANT_ID);
        $request = new Request();

        $this->expectException(NotFoundHttpException::class);
        $controller->copyForTenant($template, $request);
    }

    private function newController(): TemplateController
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($authorizationChecker);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');

        $controller = new TemplateController(
            $this->createStub(TemplateCrudConfig::class),
            $entityManager,
            $this->createStub(TemplateRepositoryInterface::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(MultiTenantManager::class),
            Template::class,
        );
        $controller->setContainer($container);

        return $controller;
    }
}
