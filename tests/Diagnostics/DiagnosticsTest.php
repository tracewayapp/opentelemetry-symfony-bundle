<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Diagnostics;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Diagnostics\Pprof;
use Traceway\OpenTelemetryBundle\Diagnostics\RequestProfile;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class DiagnosticsTest extends TestCase
{
    use OTelTestTrait;

    public function testProfileEndpointRejectsCredentialsAndQueryStrings(): void
    {
        foreach (['http://pyroscope:4040', 'https://example.org/profiles/'] as $url) {
            self::assertTrue(RequestProfile::validEndpoint($url));
        }
        foreach (['', 'file:///tmp/a', 'https://u:p@host', 'https://host?q=a', 'https://host/#a', 'https://a b/', 'https://host\\path'] as $url) {
            self::assertFalse(RequestProfile::validEndpoint($url));
        }
    }

    public function testOnlyAuthorizedRequestsGetBoundedDiagnostics(): void
    {
        $this->setUpOTel();
        $dir = sys_get_temp_dir().'/traceway-'.bin2hex(random_bytes(8));
        mkdir($dir);
        $secret = bin2hex(random_bytes(24));
        $subscriber = new DiagnosticsSubscriber($dir, [
            'enabled' => true, 'token' => $secret, 'max_per_minute' => 1, 'max_statements' => 1,
            'capture_cache' => true, 'capture_kernel_events' => true, 'capture_ai_content' => false,
        ], ['enabled' => false]);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($span)->activate();

        try {
            $request = Request::create('/');
            $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
            $request->headers->set('X-Traceway-Diagnostics', 'wrong');
            $subscriber->start($event);
            self::assertNull(Capture::current());
            $request->headers->set('X-Traceway-Diagnostics', $secret);
            $subscriber->start($event);
            $session = Capture::current();
            self::assertNotNull($session);
            self::assertTrue($session->cache);
            self::assertTrue($session->kernel);
            self::assertNull($session->ai);
            $session->statement("SELECT 'personal'", 'sqlite', 500);
            $session->statement('SELECT 2', 'sqlite', 100);
            $subscriber->reset();
            self::assertNull(Capture::current());
            $subscriber->start($event);
            self::assertNull(Capture::current(), 'Rate limit survives a container reset');
        } finally {
            $subscriber->reset();
            $scope->detach();
            $span->end();
            @unlink($dir.'/traceway-diagnostics.limit');
            rmdir($dir);
            $this->tearDownOTel();
        }

        $data = $this->exporter->getSpans()[0];
        self::assertCount(1, $data->getEvents());
        self::assertSame('SELECT ?', $data->getEvents()[0]->getAttributes()->get('db.query.text'));
        self::assertSame(1, $data->getAttributes()->get('traceway.db.capture_dropped'));
    }

    public function testProfileLabelsAndBounds(): void
    {
        $args = ['wall', 100, 1000000000, 20000000, '1234567890abcdef', str_repeat('1', 32)];
        self::assertSame('', Pprof::encode([], ...$args));
        self::assertSame('', Pprof::encode([[[['function' => str_repeat('x', 524289)]], 1]], ...$args));
        $large = str_repeat('x', 262144);
        self::assertSame('', Pprof::encode([[[['file' => $large]], 1], [[['file' => $large.'2']], 1]], ...$args));
        self::assertStringContainsString('unknown', Pprof::encode([[[null], 1]], ...$args));
        $frame = [['class' => 'App', 'function' => 'controller'], ['file' => 'request']];
        $closure = [['file' => 'template', 'closure_line' => 20], ['file' => 'request']];
        $profile = Pprof::encode([[$frame, 2], [$closure, 1]], ...$args);
        self::assertSame($profile, Pprof::encode([[$frame, 1], [$frame, 1], [$closure, 1], [[], 10], [$closure, 0]], ...$args));
        foreach (['wall', 'span_id', 'trace_id', 'App::controller', '{closure:template(20)}', $args[4], $args[5]] as $expected) {
            self::assertStringContainsString($expected, $profile);
        }
    }
}
