<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Profiling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Profiling\Profile;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\PyroscopeTransport;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

#[RequiresPhpExtension('curl')]
final class PyroscopeTransportTest extends TestCase
{
    use OTelTestTrait;

    /** @var resource */
    private $listener;
    private string $endpoint;
    private string|false $noProxy;

    protected function setUp(): void
    {
        if (!(curl_version()['features'] & \CURL_VERSION_ASYNCHDNS)) {
            self::markTestSkipped('Asynchronous DNS support required.');
        }
        $this->listener = @stream_socket_server('tcp://127.0.0.1:0');
        if (false === $this->listener) {
            self::markTestSkipped('Loopback sockets are unavailable.');
        }
        $this->noProxy = getenv('no_proxy');
        putenv('no_proxy=127.0.0.1');
        $this->endpoint = 'http://'.stream_socket_get_name($this->listener, false);
        $this->setUpOTel();
        Health::configure('test');
    }

    protected function tearDown(): void
    {
        if (!isset($this->endpoint)) {
            return;
        }
        fclose($this->listener);
        putenv(false === $this->noProxy ? 'no_proxy' : 'no_proxy='.$this->noProxy);
        Health::configure(null);
        $this->tearDownOTel();
    }

    public static function responses(): iterable
    {
        yield 'accepted' => [202, null];
        yield 'overloaded' => [503, 'profile.upload.failure'];
        yield 'redirects are never followed' => [307, 'profile.upload.failure'];
    }

    #[DataProvider('responses')]
    public function testSendsBodyBeforeResponseAndReapsCompletedTransfers(int $status, ?string $reason): void
    {
        $transport = new PyroscopeTransport($this->endpoint, 1000, true, 1, 100);
        $profile = new Profile("profile\0body", 'shop', ['region' => 'eu', 'route' => 'catalog'], 1_800_000_000, 400_000_000);
        // No concurrent HTTP server. A synchronous upload would time out here.
        self::assertSame(ProfileDelivery::Pending, $transport->send($profile));
        self::assertSame(ProfileDelivery::Full, $transport->send($profile));
        $weak = \WeakReference::create($profile);
        unset($profile);
        self::assertNull($weak->get());

        $client = stream_socket_accept($this->listener, 1);
        self::assertIsResource($client);
        stream_set_timeout($client, 1);
        try {
            $first = fgets($client);
            self::assertStringStartsWith('POST /ingest?', $first);
            parse_str(parse_url(explode(' ', $first)[1], \PHP_URL_QUERY), $query);
            self::assertSame([
                'name' => 'shop{region=eu,route=catalog}', 'format' => 'pprof',
                'spyName' => 'excimer', 'from' => '1', 'until' => '3',
            ], $query);
            while (false !== ($line = fgets($client)) && "\r\n" !== $line) {
            }
            self::assertSame("profile\0body", fread($client, 12));
            fwrite($client, "HTTP/1.1 $status response\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        } finally {
            fclose($client);
        }

        $deadline = hrtime(true) + 500_000_000;
        do {
            $transport->reap();
        } while ($transport->full() && hrtime(true) < $deadline);

        self::assertFalse($transport->full());
        $transport->reap();
        $this->assertHealth($reason);
    }

    public function testAStalledReceiverCannotKeepTheQueueFullForever(): void
    {
        $transport = new PyroscopeTransport($this->endpoint, 100, true, 1, 100);
        self::assertSame(ProfileDelivery::Pending, $transport->send(new Profile('body', 'orders', [], 1, 1)));
        usleep(120000);
        $transport->reap();
        self::assertFalse($transport->full());
        $this->assertHealth('profile.upload.failure');
    }

    public function testShutdownDoesNotWaitForAcknowledgment(): void
    {
        $transport = new PyroscopeTransport($this->endpoint, 1000, true, 1, 100);
        self::assertSame(ProfileDelivery::Pending, $transport->send(new Profile('body', 'orders', [], 1, 1)));
        $weak = \WeakReference::create($transport);
        unset($transport);
        self::assertNull($weak->get());
        $this->assertHealth('profile.upload.unconfirmed');
    }

    public function testSharedTransportReportsPendingUploadsBeforeSdkShutdown(): void
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $exporter = new OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter();
            $provider = OpenTelemetry\SDK\Metrics\MeterProvider::builder()
                ->addReader(new OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader($exporter))
                ->build();
            OpenTelemetry\API\Globals::registerInitializer(static fn ($config) => $config->withMeterProvider($provider));
            OpenTelemetry\SDK\Common\Util\ShutdownHandler::register(static function () use ($provider, $exporter) {
                $provider->shutdown();
                foreach ($exporter->collect() as $metric) {
                    foreach ($metric->data->dataPoints as $point) {
                        echo $point->attributes->get('traceway.reason').'='.$point->value;
                    }
                }
            });
            Traceway\OpenTelemetryBundle\Instrumentation\Health::configure('test');
            $transport = new Traceway\OpenTelemetryBundle\Profiling\PyroscopeTransport($argv[1], 1000, true, 1, 100);
            echo $transport->send(new Traceway\OpenTelemetryBundle\Profiling\Profile('body', 'orders', [], 1, 1))->name.' ';
            PHP;
        $process = new Process([\PHP_BINARY, '-r', $code, $this->endpoint], \dirname(__DIR__, 2), ['no_proxy' => '127.0.0.1']);
        $process->mustRun();
        self::assertSame('Pending profile.upload.unconfirmed=1', $process->getOutput());
    }

    public function testIncompleteUploadIsCancelledAtItsDeadline(): void
    {
        // cURL waits for "100 Continue" before writing a large body. The listener never responds.
        $transport = new PyroscopeTransport($this->endpoint, 1000, true, 1, 10);
        $profile = new Profile(str_repeat('x', 2_000_000), 'orders', [], 1, 1);
        self::assertSame(ProfileDelivery::TimedOut, $transport->send($profile));
        self::assertFalse($transport->full());
        $this->assertHealth(null);
    }

    private function assertHealth(?string $reason): void
    {
        $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints ?? [];
        if (null === $reason) {
            self::assertSame([], $points);

            return;
        }
        self::assertCount(1, $points);
        self::assertSame(['traceway.reason' => $reason], $points[0]->attributes->toArray());
        self::assertSame(1, $points[0]->value);
    }
}
