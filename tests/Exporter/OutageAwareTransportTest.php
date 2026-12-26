<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Exporter;

use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Exporter\OutageAwareTransport;
use Traceway\OpenTelemetryBundle\Exporter\OutageAwareTransportFactory;
use Traceway\OpenTelemetryBundle\Exporter\OutageMarker;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OutageAwareTransportTest extends TestCase
{
    use OTelTestTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/otel_outage_'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        self::forgetInProcessState();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        self::forgetInProcessState();
    }

    public function testAFailedExportPausesEverySignalOfTheCollectorInEveryProcess(): void
    {
        $traces = $this->transport(new ErrorFuture(new \RuntimeException('Export retry limit exceeded')), 'http://collector:4318/v1/traces', $sentTraces);
        $traces->send('1');
        self::assertSame(1, $sentTraces);

        // What another PHP-FPM process sees.
        self::forgetInProcessState();
        $metrics = $this->transport(new CompletedFuture(''), 'http://collector:4318/v1/metrics', $sentMetrics);
        self::assertNull($metrics->send('2')->await());
        self::assertSame(0, $sentMetrics);

        $elsewhere = $this->transport(new CompletedFuture(''), 'http://other:4318/v1/traces', $sentElsewhere);
        $elsewhere->send('3');
        self::assertSame(1, $sentElsewhere);
    }

    public function testExportsResumeAfterTheCooldownAndClearTheMarker(): void
    {
        $transport = $this->transport(new CompletedFuture(''), 'http://collector:4318/v1/traces', $sent);
        (new OutageMarker('http://collector:4318/v1/traces', $this->directory, 30))->activate();
        self::forgetInProcessState();
        $marker = (glob($this->directory.'/*') ?: [])[0];
        touch($marker, time() - 31);

        $transport->send('1');

        self::assertSame(1, $sent);
        self::assertFileDoesNotExist($marker);
    }

    public function testInspectionLeavesTheProbeAvailableAndRecoveryIsCountedOnce(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        try {
            $endpoint = 'http://collector:4318/v1/traces';
            $marker = new OutageMarker($endpoint, $this->directory, 30);
            $marker->activate();
            self::assertGreaterThan(0, $marker->remainingCooldown());
            $file = (glob($this->directory.'/*') ?: [])[0];
            touch($file, time() - 31);
            self::assertSame(0, $marker->remainingCooldown());
            self::assertFalse($marker->isProbe());
            $transport = $this->transport(new CompletedFuture(''), $endpoint, $sent);
            $transport->send('probe')->await();
            $transport->send('next')->await();
            self::assertSame(2, $sent);
            self::assertFileDoesNotExist($file);
            $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints;
            self::assertCount(1, $points);
            self::assertSame('export.recovered', $points[0]->attributes->get('traceway.reason'));
            self::assertSame(1, $points[0]->value);
        } finally {
            Health::configure(null);
            $this->tearDownOTel();
        }
    }

    public function testARefusedPayloadIsNoOutage(): void
    {
        $transport = $this->transport(new ErrorFuture(new \RuntimeException('Payload too large', 413)), 'http://collector:4318/v1/traces', $sent);

        $transport->send('1');
        $transport->send('2');

        self::assertSame(2, $sent);
    }

    #[DataProvider('answersThatWillNotChangeByThemselves')]
    public function testAnAnswerThatEveryExportWouldGetPausesThem(int $statusCode): void
    {
        $transport = $this->transport(new ErrorFuture(new \RuntimeException('Refused', $statusCode)), 'http://collector:4318/v1/traces', $sent);

        $transport->send('1');
        $transport->send('2');

        self::assertSame(1, $sent, 'Until the token or the endpoint is fixed, the next export fails the same way, and logs it again.');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function answersThatWillNotChangeByThemselves(): iterable
    {
        yield 'wrong or missing token' => [401];
        yield 'token without access' => [403];
        yield 'wrong path' => [404];
        yield 'wrong content type' => [415];
        yield 'throttled' => [429];
    }

    public function testRegisteredFactoryIsUsedByTheSdk(): void
    {
        $factories = new \ReflectionProperty(Registry::class, 'transportFactories');
        $original = $factories->getValue();

        try {
            OutageAwareTransportFactory::register(0, 30, $this->directory);
            $transport = Registry::transportFactory('http/json')->create('http://127.0.0.1:1/v1/traces', 'application/json', timeout: 0.2);
            self::assertInstanceOf(OutageAwareTransport::class, $transport);

            $transport->send('{}');
            self::assertCount(1, glob($this->directory.'/*') ?: [], 'nothing listens there');
        } finally {
            $factories->setValue(null, $original);
        }
    }

    /** @return TransportInterface<string> */
    private function transport(CompletedFuture|ErrorFuture $result, string $endpoint, ?int &$sent): TransportInterface
    {
        $sent = 0;
        $inner = $this->createStub(TransportInterface::class);
        $inner->method('send')->willReturnCallback(static function () use ($result, &$sent) {
            ++$sent;

            return $result;
        });

        return new OutageAwareTransport($inner, new OutageMarker($endpoint, $this->directory, 30));
    }

    private static function forgetInProcessState(): void
    {
        (new \ReflectionProperty(OutageMarker::class, 'activeUntil'))->setValue(null, []);
    }

    public function testAMarkerSomebodyElseTamperedWithIsIgnored(): void
    {
        $marker = new OutageMarker('http://collector:4318', $this->directory, 30);
        $marker->activate();
        self::forgetInProcessState();
        self::assertTrue($marker->isActive());
        $file = (glob($this->directory.'/*') ?: [])[0];

        touch($file, time() + 86400 * 365);
        self::assertFalse($marker->isActive(), 'a date in the future would pause exports until then');

        unlink($file);
        touch($target = $this->directory.'/target', 1000);
        symlink($target, $file);
        self::assertFalse($marker->isActive());
        $marker->activate();
        clearstatcache();
        self::assertSame(1000, filemtime($target), 'the link is replaced, not followed');
    }

    public function testOneProcessProbesTheCollectorAfterTheCooldown(): void
    {
        $marker = new OutageMarker('http://collector:4318', $this->directory, 30);
        $marker->activate();
        self::forgetInProcessState();
        touch((glob($this->directory.'/*') ?: [])[0], time() - 31);

        self::assertFalse($marker->isActive(), 'the first one tries');
        self::assertTrue($marker->isActive(), 'the others wait for its outcome');
    }

    public function testACollectorThatRefusesAPayloadIsUp(): void
    {
        (new OutageMarker('http://collector:4318/v1/traces', $this->directory, 30))->activate();
        self::forgetInProcessState();
        touch((glob($this->directory.'/*') ?: [])[0], time() - 31);

        $this->transport(new ErrorFuture(new \RuntimeException('Bad request', 400)), 'http://collector:4318/v1/traces', $sent)->send('1');

        self::assertSame(1, $sent);
        self::assertSame([], glob($this->directory.'/*'));
    }
}
