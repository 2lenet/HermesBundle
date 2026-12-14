<?php

declare(strict_types=1);

namespace App\Tests\Routing;

use Lle\HermesBundle\Controller\ConsentController;
use Lle\HermesBundle\Controller\Crudit\ConsentController as CruditConsentController;
use Lle\HermesBundle\Controller\UnsubscribeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The first matching route wins: the public routes taking an email and a token must not catch the
 * paths of the other routes, and must not be caught by the routes of the application.
 *
 * Routes are identified by their controller rather than their name: Crudit generates the names of
 * the back office routes.
 */
class RouteShadowingTest extends TestCase
{
    private const EMAIL = 'recipient@2le.net';
    private const TOKEN = 'abc123';
    // Prefix of the bundle import in APPLICATION_ROUTING
    private const PREFIX = '/hermes';
    private const APPLICATION_ROUTING = __DIR__ . '/../data/routing/routes.yaml';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function pathsAndExpectedControllers(): iterable
    {
        yield 'consent show' => [Request::METHOD_GET, '/consent/show/12', CruditConsentController::class . '::show'];
        yield 'consent edit' => [Request::METHOD_GET, '/consent/edit/12', CruditConsentController::class . '::edit'];
        // Since Crudit 1.23, delete, editdata and workflow only accept POST
        yield 'consent delete' => [
            Request::METHOD_POST,
            '/consent/delete/12',
            CruditConsentController::class . '::delete',
        ];
        yield 'consent editdata' => [
            Request::METHOD_POST,
            '/consent/editdata/12',
            CruditConsentController::class . '::editdata',
        ];
        yield 'consent workflow' => [
            Request::METHOD_POST,
            '/consent/workflow/12',
            CruditConsentController::class . '::workflowTransition',
        ];
        yield 'consent manage' => [
            Request::METHOD_GET,
            '/consent/' . self::EMAIL . '/' . self::TOKEN,
            ConsentController::class . '::manage',
        ];
        yield 'consent manage, encoded email' => [
            Request::METHOD_GET,
            '/consent/' . rawurlencode(self::EMAIL) . '/' . self::TOKEN,
            ConsentController::class . '::manage',
        ];
        yield 'consent confirm' => [
            Request::METHOD_POST,
            '/consent/confirm/' . self::EMAIL . '/1/' . self::TOKEN,
            ConsentController::class . '::confirm',
        ];
        yield 'unsubscribe confirm' => [
            Request::METHOD_POST,
            '/unsubscribe/confirm/' . self::EMAIL . '/' . self::TOKEN,
            UnsubscribeController::class . '::confirmUnsubscribtion',
        ];
        yield 'unsubscribe cancel' => [
            Request::METHOD_GET,
            '/unsubscribe/cancel/' . self::EMAIL . '/' . self::TOKEN,
            UnsubscribeController::class . '::cancelUnsubscribtion',
        ];
        yield 'unsubscribe' => [
            Request::METHOD_GET,
            '/unsubscribe/' . self::EMAIL . '/' . self::TOKEN,
            UnsubscribeController::class . '::unsubscribe',
        ];
        yield 'unsubscribe with type' => [
            Request::METHOD_GET,
            '/unsubscribe/' . self::EMAIL . '/' . self::TOKEN . '/newsletter',
            UnsubscribeController::class . '::unsubscribe',
        ];
        yield 'unsubscribe, encoded email' => [
            Request::METHOD_GET,
            '/unsubscribe/' . rawurlencode(self::EMAIL) . '/' . self::TOKEN,
            UnsubscribeController::class . '::unsubscribe',
        ];
        yield 'unsubscribe save' => [
            Request::METHOD_POST,
            '/unsubscribe/save/' . self::EMAIL . '/' . self::TOKEN . '/newsletter',
            UnsubscribeController::class . '::saveUnsubscriptions',
        ];
    }

    #[DataProvider('pathsAndExpectedControllers')]
    public function testEachPathReachesItsOwnController(string $method, string $path, string $expectedController): void
    {
        $matcher = new UrlMatcher($this->loadApplicationRoutes(), new RequestContext(method: $method));

        $parameters = $matcher->match(self::PREFIX . $path);

        $this->assertSame($expectedController, $parameters['_controller']);
    }

    /**
     * Loads the routing of an application importing the routing file of the bundle. `routes.yaml` rather
     * than `routes.xml`: Symfony 8 no longer loads XML routing.
     */
    private function loadApplicationRoutes(): RouteCollection
    {
        $locator = new FileLocator();
        $loader = new DelegatingLoader(new LoaderResolver([
            new YamlFileLoader($locator),
            new AttributeDirectoryLoader($locator, $this->controllerLoader()),
        ]));

        $routes = $loader->load(self::APPLICATION_ROUTING);
        $this->assertInstanceOf(RouteCollection::class, $routes);

        return $routes;
    }

    /**
     * Sets `_controller` the way the framework does. Its own loader moved from the FrameworkBundle to the
     * Routing component in Symfony 8.2: neither class covers every version from 7.0 to 8.x.
     */
    private function controllerLoader(): AttributeClassLoader
    {
        return new class () extends AttributeClassLoader {
            protected function configureRoute(
                Route $route,
                \ReflectionClass $class,
                \ReflectionMethod $method,
                object $attribute,
            ): void {
                $route->setDefault('_controller', $class->getName() . '::' . $method->getName());
            }
        };
    }
}
