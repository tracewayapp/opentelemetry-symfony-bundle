<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\HttpClient;

use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Traceway\OpenTelemetryBundle\HttpClient\MeteredHttpClient;
use Traceway\OpenTelemetryBundle\HttpClient\TraceableHttpClient;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

/**
 * The ways a Symfony HttpClient response ends besides getContent(): consumed
 * as a stream, abandoned after its headers, cancelled, failing mid-body, or
 * sent through base_uri. Each must still finish the span and the measurement,
 * as the metered and traced decorators are stacked in the container.
 */
final class ResponseLifecycleTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testToStreamFinishesSpanAndMeasurement(): void
    {
        $client = $this->client(new MockResponse('stream-body', ['http_code' => 200, 'response_headers' => ['content-length' => '11']]));

        $stream = $client->request('GET', 'https://api.example.com/s')->toStream();

        self::assertSame('stream-body', stream_get_contents($stream));
        $span = $this->onlySpan();
        self::assertSame(200, $span['attributes']['http.response.status_code']);
        self::assertSame(11, $span['attributes']['http.response.body.size']);
        self::assertSame(200, $this->onlyDurationPoint()['http.response.status_code']);
    }

    public function testToStreamThrowingOnAServerErrorRecordsTheStatusAndTheException(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 500]));

        try {
            $client->request('GET', 'https://api.example.com/e')->toStream(true);
            self::fail('expected ServerException');
        } catch (ServerException) {
        }

        $span = $this->onlySpan();
        self::assertSame(StatusCode::STATUS_ERROR, $span['status']);
        self::assertSame(500, $span['attributes']['http.response.status_code']);
        self::assertSame(ServerException::class, $span['attributes']['error.type']);
        self::assertSame(ServerException::class, $this->onlyDurationPoint()['error.type']);
    }

    public function testResponseDroppedAfterItsHeadersIsFinishedWithTheReceivedStatus(): void
    {
        $client = $this->client(new MockResponse(['part-one', 'part-two'], ['http_code' => 202]));

        $response = $client->request('GET', 'https://api.example.com/partial');
        foreach ($client->stream($response) as $chunk) {
            if ($chunk->isFirst()) {
                break;
            }
        }
        unset($response, $chunk);
        gc_collect_cycles();

        self::assertSame(202, $this->onlySpan()['attributes']['http.response.status_code']);
        self::assertSame(202, $this->onlyDurationPoint()['http.response.status_code']);
    }

    public function testUnreadResponseIsRecordedWithTheOutcomeSymfonyWaitedFor(): void
    {
        $client = $this->client(new MockResponse('x', ['http_code' => 201]));

        $response = $client->request('GET', 'https://api.example.com/abandoned');
        unset($response);

        self::assertSame(201, $this->onlySpan()['attributes']['http.response.status_code']);
        self::assertSame(201, $this->onlyDurationPoint()['http.response.status_code']);
    }

    public function testUnreadFailureIsRecordedAndStillThrown(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 500]));

        try {
            $client->request('POST', 'https://api.example.com/fire-and-forget');
            self::fail('Symfony reports the failure of a response nobody read');
        } catch (ServerException) {
        }

        self::assertSame(500, $this->onlySpan()['attributes']['http.response.status_code']);
        self::assertSame(StatusCode::STATUS_ERROR, $this->onlySpan()['status']);
        self::assertSame(500, $this->onlyDurationPoint()['http.response.status_code']);
    }

    public function testIdleTimeoutsWhileStreamingAreNoFailure(): void
    {
        $client = $this->client(new MockResponse((static function (): \Generator {
            yield 'a';
            yield '';
            yield 'b';
        })(), ['http_code' => 200]));

        $response = $client->request('GET', 'https://api.example.com/sse');
        $body = '';
        $timeouts = 0;
        $isDone = false;
        while (!$isDone) {
            foreach ($client->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    ++$timeouts;
                    continue;
                }
                $body .= $chunk->getContent();
                $isDone = $chunk->isLast();
            }
        }

        self::assertSame(['ab', 1], [$body, $timeouts]);
        self::assertSame(StatusCode::STATUS_UNSET, $this->onlySpan()['status']);
        self::assertArrayNotHasKey('error.type', $this->onlySpan()['attributes']);
        self::assertArrayNotHasKey('error.type', $this->onlyDurationPoint());
    }

    public function testATransportErrorTheApplicationNeverLookedAtIsStillThrown(): void
    {
        $client = $this->client(new MockResponse([new \RuntimeException('connection refused')]));
        $response = $client->request('GET', 'https://api.example.com/t');

        try {
            foreach ($client->stream($response) as $chunk) {
                unset($chunk);
            }
            self::fail('without the decorators this loop throws');
        } catch (TransportException) {
        }

        self::assertSame(StatusCode::STATUS_ERROR, $this->onlySpan()['status']);
    }

    public function testCancellationIsNoError(): void
    {
        $client = $this->client(new MockResponse('body', ['http_code' => 200]));

        $client->request('GET', 'https://api.example.com/c')->cancel();

        self::assertSame(StatusCode::STATUS_UNSET, $this->onlySpan()['status']);
        self::assertArrayNotHasKey('error.type', $this->onlySpan()['attributes']);
        self::assertArrayNotHasKey('error.type', $this->onlyDurationPoint());
    }

    public function testCancellingAfterHeadersPreservesOnlyTheFinalResponse(): void
    {
        $inner = $this->createMock(ResponseInterface::class);
        $inner->expects(self::exactly(2))->method('cancel');
        $inner->expects(self::never())->method('getStatusCode');
        $inner->method('getInfo')->willReturnCallback(static fn (?string $type = null) => match ($type) {
            'http_code' => 429,
            'response_headers' => ['HTTP/1.1 302 Found', 'X-Request-Id: redirect', 'HTTP/2 429', null, 'X-Request-Id: final'],
            default => null,
        });
        $response = $this->wrappedResponse($inner);
        $response->cancel();
        $response->cancel();

        $span = $this->onlySpan();
        self::assertSame(StatusCode::STATUS_ERROR, $span['status']);
        self::assertSame(['final'], $span['attributes']['http.response.header.x-request-id']);
        foreach ([$span['attributes'], $this->onlyDurationPoint()] as $attributes) {
            self::assertSame(429, $attributes['http.response.status_code']);
            self::assertSame('429', $attributes['error.type']);
        }
    }

    public function testBrokenTransportInfoDoesNotPreventCancellation(): void
    {
        $inner = $this->createMock(ResponseInterface::class);
        $inner->expects(self::once())->method('cancel');
        $inner->method('getInfo')->willThrowException(new TransportException('unavailable'));

        $this->wrappedResponse($inner)->cancel();

        self::assertSame(StatusCode::STATUS_UNSET, $this->onlySpan()['status']);
        self::assertArrayNotHasKey('error.type', $this->onlyDurationPoint());
    }

    public function testUnreadResponseWithoutTransportInfoReleasesTheSpan(): void
    {
        $inner = $this->createStub(ResponseInterface::class);
        $inner->method('getInfo')->willThrowException(new TransportException('unavailable'));
        $response = $this->wrappedResponse($inner);
        $weak = \WeakReference::create($response);
        unset($response);

        self::assertNull($weak->get());
        self::assertSame(StatusCode::STATUS_UNSET, $this->onlySpan()['status']);
        self::assertArrayNotHasKey('http.response.status_code', $this->onlySpan()['attributes']);
    }

    public function testReadableBodySurvivesFailureToResolveTheStatus(): void
    {
        $inner = $this->createStub(ResponseInterface::class);
        $inner->method('getContent')->willReturn('body');
        $inner->method('getStatusCode')->willThrowException(new TransportException('status unavailable'));
        $inner->method('getInfo')->willThrowException(new \LogicException('metadata unavailable'));

        self::assertSame('body', $this->wrappedResponse($inner)->getContent());

        $span = $this->onlySpan();
        self::assertSame(StatusCode::STATUS_ERROR, $span['status']);
        foreach ([$span['attributes'], $this->onlyDurationPoint()] as $attributes) {
            self::assertSame(TransportException::class, $attributes['error.type']);
            self::assertArrayNotHasKey('http.response.status_code', $attributes);
        }
    }

    public function testEffectiveUrlAndBodySizeAreAvailableWhenHeaderLookupsFail(): void
    {
        $inner = $this->createStub(ResponseInterface::class);
        $inner->method('getContent')->willReturn('body');
        $inner->method('getStatusCode')->willReturn(200);
        $inner->method('getHeaders')->willThrowException(new TransportException('headers unavailable'));
        $url = 'https://api.example.com:8443/items';
        $inner->method('getInfo')->willReturnCallback(static fn (?string $type = null) => match ($type) {
            null => ['url' => $url],
            'url' => $url,
            default => throw new TransportException('metadata unavailable'),
        });

        self::assertSame('body', $this->wrappedResponse($inner)->getContent());

        $span = $this->onlySpan();
        self::assertSame(StatusCode::STATUS_UNSET, $span['status']);
        self::assertSame(4, $span['attributes']['http.response.body.size']);
        self::assertSame($url, $span['attributes']['url.full']);
        foreach ([$span['attributes'], $this->onlyDurationPoint()] as $attributes) {
            self::assertSame('api.example.com', $attributes['server.address']);
            self::assertSame(8443, $attributes['server.port']);
        }
    }

    public function testMixedStreamPreservesResponseIdentityAndExclusions(): void
    {
        $transport = new MockHttpClient([new MockResponse('ignored'), new MockResponse('traced')]);
        $client = new MeteredHttpClient(new TraceableHttpClient($transport, 'test', ['ignored.test']), 'test', ['ignored.test']);
        $ignored = $client->request('GET', 'https://ignored.test/');
        $traced = $client->request('GET', 'https://api.example.com/');
        $bodies = [];
        foreach ($client->stream([$ignored, $traced]) as $response => $chunk) {
            $id = spl_object_id($response);
            $bodies[$id] = ($bodies[$id] ?? '').$chunk->getContent();
        }

        self::assertSame('ignored', $bodies[spl_object_id($ignored)]);
        self::assertSame('traced', $bodies[spl_object_id($traced)]);
        self::assertSame('api.example.com', $this->onlySpan()['attributes']['server.address']);
        self::assertSame('api.example.com', $this->onlyDurationPoint()['server.address']);
    }

    public function testConfiguredHeadersAreCaptured(): void
    {
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse('', ['response_headers' => ['X-Request-Id' => 'r1']])), 'test', [], ['X-Tenant', 'Authorization', 'Accept'], ['X-Request-Id']);

        $client->request('GET', 'https://api.example.com/', ['headers' => ['X-Tenant' => 'acme', 'Authorization' => 'Bearer secret', 'Accept: text/plain']])->getStatusCode();

        $attributes = $this->onlySpan()['attributes'];
        self::assertSame(['acme'], $attributes['http.request.header.x-tenant']);
        self::assertSame(['REDACTED'], $attributes['http.request.header.authorization']);
        self::assertSame(['text/plain'], $attributes['http.request.header.accept']);
        self::assertSame(['r1'], $attributes['http.response.header.x-request-id']);
    }

    public function testTransportErrorAfterTheHeadersKeepsTheReceivedStatus(): void
    {
        $client = $this->client(new MockResponse([new \RuntimeException('connection reset')]));
        $response = $client->request('GET', 'https://api.example.com/t');

        try {
            foreach ($client->stream($response) as $chunk) {
                $chunk->getContent();
            }
            self::fail('expected TransportException');
        } catch (TransportException) {
        }

        $span = $this->onlySpan();
        self::assertSame(StatusCode::STATUS_ERROR, $span['status']);
        self::assertSame(200, $span['attributes']['http.response.status_code']);
        self::assertSame(TransportException::class, $span['attributes']['error.type']);
        self::assertSame(TransportException::class, $this->onlyDurationPoint()['error.type']);
    }

    public function testRelativeUrlIsRecordedAsTheAbsoluteUrlActuallySent(): void
    {
        $client = $this->client(new MockResponse('ok'))->withOptions(['base_uri' => 'https://api.example.com:8443/v1/']);

        $client->request('GET', 'items')->getContent();

        $span = $this->onlySpan();
        self::assertSame('https://api.example.com:8443/v1/items', $span['attributes']['url.full']);
        self::assertSame(8443, $span['attributes']['server.port']);
        self::assertSame(8443, $this->onlyDurationPoint()['server.port']);
    }

    private function client(MockResponse $response): HttpClientInterface
    {
        return new MeteredHttpClient(new TraceableHttpClient(new MockHttpClient($response), 'test'), 'test');
    }

    private function wrappedResponse(ResponseInterface $response): ResponseInterface
    {
        $transport = $this->createStub(HttpClientInterface::class);
        $transport->method('request')->willReturn($response);
        $traced = new TraceableHttpClient($transport, 'test', capturedResponseHeaders: ['X-Request-Id']);

        return (new MeteredHttpClient($traced, 'test'))->request('GET', '/items');
    }

    /** @return array{status: string, attributes: array<string, mixed>} */
    private function onlySpan(): array
    {
        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);

        return ['status' => $spans[0]->getStatus()->getCode(), 'attributes' => $spans[0]->getAttributes()->toArray()];
    }

    /** @return array<string, mixed> */
    private function onlyDurationPoint(): array
    {
        $points = [...($this->collectMetrics()['http.client.request.duration'] ?? null)?->data->dataPoints ?? []];
        self::assertCount(1, $points);
        self::assertSame(1, $points[0]->count);

        return $points[0]->attributes->toArray();
    }
}
