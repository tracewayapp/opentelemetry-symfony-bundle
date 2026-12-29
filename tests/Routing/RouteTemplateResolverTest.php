<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Traceway\OpenTelemetryBundle\Routing\RouteTemplateCacheFile;
use Traceway\OpenTelemetryBundle\Routing\RouteTemplateCacheWarmer;
use Traceway\OpenTelemetryBundle\Routing\RouteTemplateResolver;

final class RouteTemplateResolverTest extends TestCase
{
    public function testUnroutedRequestReturnsNull(): void
    {
        $resolver = new RouteTemplateResolver();
        $request = Request::create('/api/items/5', 'GET');

        self::assertNull($resolver->resolve($request));
    }

    public function testRouterTemplateIsPreferred(): void
    {
        $collection = new RouteCollection();
        $collection->add('api_item_show', new Route('/api/items/{id}.{_format}'));

        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        $resolver = new RouteTemplateResolver($router);
        $request = Request::create('/api/items/5', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => '5']);

        self::assertSame('/api/items/{id}.{_format}', $resolver->resolve($request));
    }

    public function testSynthesisFallbackWhenRouteUnknownToRouter(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn(new RouteCollection());

        $resolver = new RouteTemplateResolver($router);
        $request = Request::create('/api/items/5', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => '5']);

        self::assertSame('/api/items/{id}', $resolver->resolve($request));
    }

    public function testSynthesisDoesNotCorruptStaticSegments(): void
    {
        $resolver = new RouteTemplateResolver();
        $request = Request::create('/api/items/a', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['key' => 'a']);

        self::assertSame('/api/items/{key}', $resolver->resolve($request));
    }

    public function testSynthesisReplacesEachMatchingSegmentOnlyOnce(): void
    {
        $request = Request::create('/01/1/1/0/0');
        $request->attributes->set('_route', 'numbered');
        $request->attributes->set('_route_params', ['first' => 1, 'second' => '1', 'zero' => 0]);

        self::assertSame('/01/{first}/{second}/{zero}/0', (new RouteTemplateResolver())->resolve($request));
    }

    public function testSynthesisWithoutParamsReturnsNull(): void
    {
        $resolver = new RouteTemplateResolver();
        $request = Request::create('/api/items', 'GET');
        $request->attributes->set('_route', 'api_item_list');

        self::assertNull($resolver->resolve($request), 'a raw path is not a template and would explode http.route cardinality');
    }

    public function testSynthesisWithUnmatchableParamsReturnsNull(): void
    {
        $resolver = new RouteTemplateResolver();
        $request = Request::create('/api/items/abc', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => 'transformed-value']);

        self::assertNull($resolver->resolve($request), 'no substitution happened, so no template can be claimed');
    }

    public function testRouterLookupIsCachedPerRouteName(): void
    {
        $collection = new RouteCollection();
        $collection->add('api_item_show', new Route('/api/items/{id}'));

        $router = $this->createMock(RouterInterface::class);
        $router->expects(self::once())->method('getRouteCollection')->willReturn($collection);

        $resolver = new RouteTemplateResolver($router);

        $request = Request::create('/api/items/5', 'GET');
        $request->attributes->set('_route', 'api_item_show');

        self::assertSame('/api/items/{id}', $resolver->resolve($request));
        self::assertSame('/api/items/{id}', $resolver->resolve($request));
    }

    public function testRouterThrowingFallsBackToSynthesis(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willThrowException(new \RuntimeException('no collection'));

        $resolver = new RouteTemplateResolver($router);
        $request = Request::create('/api/items/5', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => '5']);

        self::assertSame('/api/items/{id}', $resolver->resolve($request));
    }

    public function testWarmedMapIsPreferredAndAvoidsRouter(): void
    {
        $cacheDir = sys_get_temp_dir().'/otel-route-test-'.uniqid('', true);
        mkdir($cacheDir);

        try {
            $collection = new RouteCollection();
            $collection->add('api_item_show', new Route('/api/items/{id}'));

            $router = $this->createStub(RouterInterface::class);
            $router->method('getRouteCollection')->willReturn($collection);

            $warmer = new RouteTemplateCacheWarmer($router);
            $warmer->warmUp($cacheDir);

            // A different router that must never be consulted at runtime.
            $runtimeRouter = $this->createMock(RouterInterface::class);
            $runtimeRouter->expects(self::never())->method('getRouteCollection');

            $resolver = new RouteTemplateResolver($runtimeRouter, $cacheDir);
            $request = Request::create('/api/items/5', 'GET');
            $request->attributes->set('_route', 'api_item_show');

            self::assertSame('/api/items/{id}', $resolver->resolve($request));
        } finally {
            @unlink(RouteTemplateCacheFile::pathIn($cacheDir));
            @rmdir($cacheDir);
        }
    }

    public function testWarmedMapResolvesALocalizedRouteWithoutTheRouter(): void
    {
        $cacheDir = sys_get_temp_dir().'/otel-route-test-'.uniqid('', true);
        mkdir($cacheDir);

        try {
            // How the routing loaders store a localized route: one entry per locale, <name>.<locale>.
            $collection = new RouteCollection();
            $collection->add('catalog.en', new Route('/en/catalog/{path}', ['_locale' => 'en', '_canonical_route' => 'catalog'], ['path' => '.+']));
            $collection->add('catalog.fr', new Route('/fr/catalogue/{path}', ['_locale' => 'fr', '_canonical_route' => 'catalog'], ['path' => '.+']));

            $router = $this->createStub(RouterInterface::class);
            $router->method('getRouteCollection')->willReturn($collection);

            $warmer = new RouteTemplateCacheWarmer($router);
            $warmer->warmUp($cacheDir);

            $runtimeRouter = $this->createMock(RouterInterface::class);
            $runtimeRouter->expects(self::never())->method('getRouteCollection');

            $resolver = new RouteTemplateResolver($runtimeRouter, $cacheDir);
            $request = Request::create('/fr/catalogue/a/b', 'GET');
            $request->attributes->add((new UrlMatcher($collection, new RequestContext()))->match('/fr/catalogue/a/b'));

            self::assertSame('catalog', $request->attributes->get('_route'), 'the matcher reports the canonical name');
            self::assertSame('/fr/catalogue/{path}', $resolver->resolve($request));
        } finally {
            @unlink(RouteTemplateCacheFile::pathIn($cacheDir));
            @rmdir($cacheDir);
        }
    }

    public function testWarmedMapPrefersTheExactRouteNameOverItsLocalizedForm(): void
    {
        $cacheDir = sys_get_temp_dir().'/otel-route-test-'.uniqid('', true);
        mkdir($cacheDir);

        try {
            $collection = new RouteCollection();
            $collection->add('catalog', new Route('/{_locale}/catalog'));
            $collection->add('catalog.fr', new Route('/fr/other'));

            $router = $this->createStub(RouterInterface::class);
            $router->method('getRouteCollection')->willReturn($collection);

            $warmer = new RouteTemplateCacheWarmer($router);
            $warmer->warmUp($cacheDir);

            $resolver = new RouteTemplateResolver(null, $cacheDir);
            $request = Request::create('/fr/catalog', 'GET');
            $request->attributes->set('_route', 'catalog');
            $request->attributes->set('_locale', 'fr');

            self::assertSame('/{_locale}/catalog', $resolver->resolve($request));
        } finally {
            @unlink(RouteTemplateCacheFile::pathIn($cacheDir));
            @rmdir($cacheDir);
        }
    }

    public function testMissingWarmedFileFallsBackToRouter(): void
    {
        $collection = new RouteCollection();
        $collection->add('api_item_show', new Route('/api/items/{id}'));

        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        $resolver = new RouteTemplateResolver($router, sys_get_temp_dir().'/does-not-exist-'.uniqid('', true));
        $request = Request::create('/api/items/5', 'GET');
        $request->attributes->set('_route', 'api_item_show');

        self::assertSame('/api/items/{id}', $resolver->resolve($request));
    }

    public function testTheClientCannotSpellTheBasePathInItsOwnWay(): void
    {
        $request = Request::create('/%73h%6Fp/foo/1', server: ['SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/app/shop/index.php', 'PHP_SELF' => '/shop/index.php']);
        $request->attributes->set('_route', 'foo');
        $request->attributes->set('_route_params', ['id' => '1']);

        self::assertSame('/%73h%6Fp', $request->getBasePath());
        self::assertSame('/shop/foo/{id}', (new RouteTemplateResolver())->resolve($request));
    }
}
