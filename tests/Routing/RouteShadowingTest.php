<?php

namespace App\Tests\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The bundle routes are loaded from the `Controller/` directory, and the first matching route wins:
 * the public routes taking an email and a token must not catch the paths of the other routes.
 */
class RouteShadowingTest extends TestCase
{
    private const EMAIL = 'recipient@2le.net';
    private const TOKEN = 'abc123';
    private const PREFIX = '/hermes';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function pathsAndExpectedRoutes(): iterable
    {
        yield 'consent show' => [Request::METHOD_GET, '/consent/show/12', 'lle_hermes_crudit_consent_show'];
        yield 'consent edit' => [Request::METHOD_GET, '/consent/edit/12', 'lle_hermes_crudit_consent_edit'];
        yield 'consent delete' => [Request::METHOD_GET, '/consent/delete/12', 'lle_hermes_crudit_consent_delete'];
        yield 'consent editdata' => [Request::METHOD_GET, '/consent/editdata/12', 'lle_hermes_crudit_consent_editdata'];
        yield 'consent workflow' => [
            Request::METHOD_GET,
            '/consent/workflow/12',
            'lle_hermes_crudit_consent_workflowtransition',
        ];
        yield 'consent manage' => [
            Request::METHOD_GET,
            '/consent/' . self::EMAIL . '/' . self::TOKEN,
            'consent_manage',
        ];
        yield 'consent confirm' => [
            Request::METHOD_GET,
            '/consent/confirm/' . self::EMAIL . '/1/' . self::TOKEN,
            'confirm_consent',
        ];
        yield 'unsubscribe confirm' => [
            Request::METHOD_GET,
            '/unsubscribe/confirm/' . self::EMAIL . '/' . self::TOKEN,
            'confirm_unsubscribe',
        ];
        yield 'unsubscribe cancel' => [
            Request::METHOD_GET,
            '/unsubscribe/cancel/' . self::EMAIL . '/' . self::TOKEN,
            'cancel_unsubscribe',
        ];
        yield 'unsubscribe' => [Request::METHOD_GET, '/unsubscribe/' . self::EMAIL . '/' . self::TOKEN, 'unsubscribe'];
        yield 'unsubscribe with type' => [
            Request::METHOD_GET,
            '/unsubscribe/' . self::EMAIL . '/' . self::TOKEN . '/newsletter',
            'unsubscribe',
        ];
        yield 'unsubscribe save' => [
            Request::METHOD_POST,
            '/unsubscribe/save/' . self::EMAIL . '/' . self::TOKEN . '/newsletter',
            'save_unsubscribe',
        ];
    }

    #[DataProvider('pathsAndExpectedRoutes')]
    public function testEachPathReachesItsOwnRoute(string $method, string $path, string $expectedRoute): void
    {
        $matcher = new UrlMatcher($this->loadApplicationRoutes(), new RequestContext(method: $method));

        $parameters = $matcher->match(self::PREFIX . $path);

        $this->assertSame($expectedRoute, $parameters['_route']);
    }

    /**
     * Imported the way an application does it (`resource: '@LleHermesBundle/...'`, `prefix: /hermes`),
     * next to its own routes: the priorities must survive the import.
     */
    private function loadApplicationRoutes(): RouteCollection
    {
        $controllerDirectory = dirname(__DIR__, 2) . '/src/Controller';
        $loader = new AttributeDirectoryLoader(new FileLocator(), new AttributeRouteControllerLoader());
        $bundleRoutes = $loader->load($controllerDirectory, 'attribute');
        $this->assertInstanceOf(RouteCollection::class, $bundleRoutes);
        $bundleRoutes->addPrefix(self::PREFIX);

        $applicationRoutes = new RouteCollection();
        $applicationRoutes->add('app_home', new Route('/'));
        $applicationRoutes->addCollection($bundleRoutes);

        return $applicationRoutes;
    }
}
