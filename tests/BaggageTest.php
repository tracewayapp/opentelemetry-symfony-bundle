<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests;

use GuzzleHttp\Psr7\Request as PsrRequest;
use OpenTelemetry\API\Baggage\Baggage as SdkBaggage;
use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\BaggageInterface;
use Traceway\OpenTelemetryBundle\DependencyInjection\OpenTelemetryExtension;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestTracer;
use Traceway\OpenTelemetryBundle\HttpClient\TraceableHttpClient;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;
use Traceway\OpenTelemetryBundle\Tests\Functional\OpenTelemetryTestKernel;

final class BaggageTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
        Globals::registerInitializer(static fn (Configurator $config) => $config->withPropagator(new MultiTextMapPropagator([
            TraceContextPropagator::getInstance(), BaggagePropagator::getInstance(),
        ])));
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testNestedValuesAreRestoredAfterAnException(): void
    {
        $before = Context::getCurrent();
        $baggage = new Baggage(['tenant', 'region', 'authorization']);
        $value = $baggage->with(['tenant' => 'acme', 'region' => 'eu', 'authorization' => 'secret', 'extra' => 'no'], static function () use ($baggage): string {
            self::assertSame(['tenant' => 'acme', 'region' => 'eu'], $baggage->all());
            self::assertNull(SdkBaggage::getCurrent()->getValue('authorization'));
            try {
                $baggage->with(['tenant' => null, 'region' => 'us'], static function () use ($baggage): void {
                    self::assertSame(['region' => 'us'], $baggage->all());
                    throw new \LogicException('failed');
                });
            } catch (\LogicException $error) {
                self::assertSame('failed', $error->getMessage());
            }
            self::assertSame('acme', $baggage->get('tenant'));

            return $baggage->get('region');
        });
        self::assertSame('eu', $value);
        self::assertSame($before, Context::getCurrent());
        self::assertSame([], $baggage->all());
    }

    public function testLimitsApplyToEncodedBytesAndUntrustedSdkEntries(): void
    {
        $baggage = new Baggage(['bad', 'long', 'team', 'a', 'b', 'ignored'], maxEntries: 2, maxValueBytes: 5, maxBytes: 12);
        $scope = SdkBaggage::getBuilder()->set('bad', "\r\n")->set('long', '123456')->set('team', 'a b')->set('a', '1')->set('b', '2')->build()->activate();
        try {
            self::assertSame(['team' => 'a b'], $baggage->all(), 'team=a%20b leaves too little space for a second key');
            self::assertSame(['a' => '1', 'b' => '2'], $baggage->with(['team' => null, 'ignored' => '3'], $baggage->all(...)));
            self::assertSame([], (new Baggage())->all());
        } finally {
            $scope->detach();
        }
    }

    public function testUnboundFibersDoNotReadAnotherOperationsValues(): void
    {
        $baggage = new Baggage(['team']);
        $baggage->with(['team' => 'parent'], static function () use ($baggage): void {
            $read = static fn (): ?string => $baggage->get('team');
            $fiber = new \Fiber($read);
            $fiber->start();
            self::assertNull($fiber->getReturn());
            $child = new \Fiber(FiberContext::wrap($read));
            $child->start();
            self::assertSame('parent', $child->getReturn());
        });
        self::assertNull(Context::storage()->scope());
    }

    public function testIncomingHeadersAreBoundedWithoutLosingTraceContext(): void
    {
        $baggage = new Baggage(['team', 'region'], maxBytes: 48);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $subscriber = new OpenTelemetrySubscriber(capturedRequestHeaders: ['baggage'], baggage: $baggage);
        $traceId = str_repeat('1', 32);
        foreach ([
            [['team=blue;private,foo=hidden', 'region=eu'], ['team' => 'blue', 'region' => 'eu']],
            [['team=blue', 'another='.str_repeat('a', 50)], []],
            [['team=blue%0d%0aBAD'], []],
            [[], []],
        ] as [$headers, $expected]) {
            $request = Request::create('/');
            $request->headers->set('baggage', $headers);
            $request->headers->set('traceparent', '00-'.$traceId.'-'.str_repeat('2', 16).'-01');
            $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            try {
                self::assertSame($expected, $baggage->all());
                self::assertNull(SdkBaggage::getCurrent()->getValue('foo'));
                self::assertSame($traceId, Span::getCurrent()->getContext()->getTraceId());
                self::assertSame($headers, $request->headers->all('baggage'));
            } finally {
                $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));
            }
            self::assertNull(Context::storage()->scope());
        }
        self::assertSame(['REDACTED'], $this->exporter->getSpans()[0]->getAttributes()->get('http.request.header.baggage'));
        $context = $baggage->extract(new HeaderBag(['baggage' => 'team=blue;private']), Context::getRoot());
        self::assertSame('', SdkBaggage::fromContext($context)->getEntry('team')->getMetadata()->getValue());
    }

    public function testOnlySelectedHostsReceiveFilteredBaggage(): void
    {
        $baggage = new Baggage(['team']);
        $scope = SdkBaggage::getBuilder()->set('team', 'blue')->set('token', 'secret')->build()->activate();
        try {
            foreach ([[['shop.test'], true], [['other.test'], false], [[], false]] as [$hosts, $allowed]) {
                $headers = [];
                $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): MockResponse {
                    $headers = $options['normalized_headers'];

                    return new MockResponse();
                });
                $client = new TraceableHttpClient($mock, propagateTo: $hosts, baggage: $baggage);
                $client->request('GET', 'https://shop.test/', ['headers' => ['BAGGAGE: token=legacy', 'baggage' => 'team=untrusted']])->getContent();
                self::assertSame($allowed ? ['baggage: team=blue'] : [], $headers['baggage'] ?? []);

                $tracer = new RequestTracer(propagateTo: $hosts, baggage: $baggage);
                [$span, $request] = $tracer->start(new PsrRequest('GET', 'https://shop.test/', ['baggage' => 'token=legacy']));
                $span->end();
                self::assertSame($allowed ? 'team=blue' : '', $request->getHeaderLine('baggage'));
                self::assertSame($allowed || [] === $hosts, $request->hasHeader('traceparent'));
            }
        } finally {
            $scope->detach();
        }
    }

    public function testMessengerTransfersOnlyAllowedValuesAndClearsThemBetweenDeliveries(): void
    {
        $baggage = new Baggage(['team']);
        $tracing = new OpenTelemetryMiddleware(rootSpans: true, baggage: $baggage);
        $producer = new MessageBus([$tracing]);
        $sent = $baggage->with(['team' => 'blue', 'denied' => 'raw'], static fn (): Envelope => $producer->dispatch(new \stdClass()));
        self::assertSame('team=blue', $sent->last(TraceContextStamp::class)->getHeaders()['baggage']);
        $stamped = $producer->dispatch(new \stdClass(), [new TraceContextStamp(['baggage' => 'team=blue,denied=raw', 'other' => 'kept'], 50.0)]);
        self::assertSame(['other' => 'kept', 'baggage' => 'team=blue'], $stamped->last(TraceContextStamp::class)->getHeaders());
        self::assertSame(50.0, $stamped->last(TraceContextStamp::class)->getSentAt());
        $observed = [];
        $consumer = new MessageBus([$tracing, new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static function () use (&$observed, $baggage): void {
                $observed[] = $baggage->all();
            }],
        ]))]);
        $consumer->dispatch($sent, [new ReceivedStamp('async')]);
        $consumer->dispatch(new \stdClass(), [new ReceivedStamp('async')]);
        self::assertSame([['team' => 'blue'], []], $observed);
        self::assertNull(Context::storage()->scope());
    }

    public function testServiceIsAvailableWithAndWithoutAnAllowlist(): void
    {
        foreach ([[], ['team']] as $keys) {
            $kernel = new OpenTelemetryTestKernel([] === $keys ? [] : ['traces' => [
                'baggage' => ['allowed_keys' => $keys],
                'http_client' => ['psr18' => true, 'guzzle' => true],
                'doctrine' => ['diagnostics' => true],
            ]]);
            $kernel->boot();
            try {
                $baggage = $kernel->getContainer()->get(BaggageInterface::class);
                self::assertSame([] === $keys ? [] : ['team' => 'blue'], $baggage->with(['team' => 'blue'], $baggage->all(...)));
            } finally {
                $kernel->shutdown();
            }
        }
    }

    public function testInvalidKeysFailDuringConfiguration(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new OpenTelemetryExtension())->load([['traces' => ['baggage' => ['allowed_keys' => ['bad,header']]]]], new ContainerBuilder());
    }
}
