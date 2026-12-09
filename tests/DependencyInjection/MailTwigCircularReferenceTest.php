<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\DependencyInjection;

use Lle\HermesBundle\Twig\HermesExtension;
use Lle\HermesBundle\Twig\MailTwigEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\ExtensionInterface;
use Twig\Loader\ArrayLoader;

/**
 * A project extension given to the mail environment (`lle_hermes.mail_twig.extensions`) may depend
 * on the application environment, which holds `HermesExtension`, which holds the mail environment:
 * twig → HermesExtension → MailTwigEnvironment → project extension → twig.
 *
 * TwigBundle adds the extensions with `addExtension()` calls, not in the constructor: the container
 * resolves the cycle, whichever service is requested first.
 */
class MailTwigCircularReferenceTest extends TestCase
{
    private const TWIG = 'twig';
    private const ROUTER = 'router';
    private const PROJECT_EXTENSION = 'app.twig_extension';
    private const DUMPED_CONTAINER_PREFIX = 'MailTwigCircularReferenceContainer';

    /**
     * @return iterable<string, array{string}>
     */
    public static function firstRequestedServices(): iterable
    {
        yield 'application environment first' => [self::TWIG];
        yield 'mail environment first' => [MailTwigEnvironment::class];
    }

    #[DataProvider('firstRequestedServices')]
    public function testProjectExtensionDependingOnTheApplicationEnvironment(string $firstService): void
    {
        $container = $this->dumpedContainer();
        $container->set(self::ROUTER, $this->createMock(RouterInterface::class));

        $container->get($firstService);

        $twig = $container->get(self::TWIG);
        $projectExtension = $container->get(self::PROJECT_EXTENSION);
        $mailTwig = $container->get(MailTwigEnvironment::class);
        self::assertInstanceOf(Environment::class, $twig);
        self::assertInstanceOf(ExtensionInterface::class, $projectExtension);
        self::assertInstanceOf(MailTwigEnvironment::class, $mailTwig);
        self::assertSame($twig, (new \ReflectionProperty($projectExtension, 'twig'))->getValue($projectExtension));
        self::assertSame($projectExtension, $mailTwig->getExtension($projectExtension::class));
        self::assertTrue($twig->hasExtension(HermesExtension::class));
    }

    /**
     * Factory of the project extension: an extension of the application, built with its environment.
     */
    public static function createProjectExtension(Environment $twig): ExtensionInterface
    {
        return new class ($twig) extends AbstractExtension {
            public Environment $twig;

            public function __construct(Environment $twig)
            {
                $this->twig = $twig;
            }
        };
    }

    private function dumpedContainer(): Container
    {
        $builder = new ContainerBuilder();
        $builder->register(self::ROUTER, RouterInterface::class)->setSynthetic(true);
        $builder->register(self::PROJECT_EXTENSION, ExtensionInterface::class)
            ->setFactory([self::class, 'createProjectExtension'])
            ->setArguments([new Reference(self::TWIG)])
            ->setPublic(true);
        $builder->register(MailTwigEnvironment::class, MailTwigEnvironment::class)
            ->setArguments([[new Reference(self::PROJECT_EXTENSION)]])
            ->setPublic(true);
        $builder->register(HermesExtension::class, HermesExtension::class)
            ->setArguments([new Reference(MailTwigEnvironment::class), new Reference(self::ROUTER)]);
        $builder->register(self::TWIG, Environment::class)
            ->setArguments([new Definition(ArrayLoader::class)])
            ->addMethodCall('addExtension', [new Reference(HermesExtension::class)])
            ->setPublic(true);
        $builder->compile();

        // The dumped container is the one applications run: it is the one that must resolve the cycle.
        $containerClass = self::DUMPED_CONTAINER_PREFIX . bin2hex(random_bytes(4));
        $containerFile = tempnam(sys_get_temp_dir(), self::DUMPED_CONTAINER_PREFIX);
        file_put_contents($containerFile, (new PhpDumper($builder))->dump(['class' => $containerClass]));
        require $containerFile;
        unlink($containerFile);

        $container = new $containerClass();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}
