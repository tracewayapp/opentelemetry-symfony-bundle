<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Instrumentation;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Exporter\OutageAwareTransport;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\PolicySampler;
use Traceway\OpenTelemetryBundle\Instrumentation\SamplingVoterInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanAttributeProviderInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanNameResolverInterface;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class PolicySamplerTest extends TestCase
{
    use OTelTestTrait;

    public function testVotersAndBudgetRespectMainSpanLifetimes(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        try {
            $voter = $this->createMock(SamplingVoterInterface::class);
            $voter->expects(self::exactly(3))->method('vote')->willReturnOnConsecutiveCalls(false, true, null);
            $sampler = new PolicySampler(new AlwaysOnSampler(), [$voter], 2);
            $exporter = new InMemoryExporter();
            $tracer = (new TracerProvider(new SimpleSpanProcessor($exporter), $sampler))->getTracer('test');
            self::assertFalse($tracer->spanBuilder('excluded')->startSpan()->isRecording());
            for ($i = 0; $i < 2; ++$i) {
                $root = $tracer->spanBuilder('root')->startSpan();
                $open = OpenSpan::activate($this, $root, MainSpan::contextFor($root));
                try {
                    $tracer->spanBuilder('allowed')->startSpan()->end();
                    self::assertFalse($tracer->spanBuilder('over budget')->startSpan()->isRecording());
                } finally {
                    $open->end();
                }
            }
            self::assertCount(4, $exporter->getSpans());
            self::assertSame(1, $exporter->getSpans()[1]->getAttributes()->get('traceway.spans_dropped'));
            self::assertSame(2, $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints[0]->value);
        } finally {
            Health::configure(null);
            $this->tearDownOTel();
        }
    }

    public function testTransportFailureIsCountedAndRemainsVisibleToExporter(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        try {
            $error = new \RuntimeException('Collector unavailable');
            $sender = $this->createStub(TransportInterface::class);
            $sender->method('send')->willThrowException($error);
            $transport = new OutageAwareTransport($sender, null);
            try {
                $transport->send('payload')->await();
                self::fail('Expected a failed future');
            } catch (\RuntimeException $e) {
                self::assertSame($error, $e);
            }
            $point = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints[0];
            self::assertSame(1, $point->value);
            self::assertSame('export.failure', $point->attributes->get('traceway.reason'));
        } finally {
            Health::configure(null);
            $this->tearDownOTel();
        }
    }

    public function testCustomSpanMetadataAndFailureIsolation(): void
    {
        $this->setUpOTel();
        try {
            $attributes = $this->createStub(SpanAttributeProviderInterface::class);
            $attributes->method('attributes')->willReturn(['app.plan' => 'pro']);
            $resolver = $this->createStub(SpanNameResolverInterface::class);
            $resolver->method('resolve')->willReturn('GET /plans');
            $failure = $this->createStub(SpanAttributeProviderInterface::class);
            $failure->method('attributes')->willThrowException(new \RuntimeException());
            $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET')->startSpan();
            (new SpanCustomization([$attributes], [$resolver]))->apply($span, Request::create('/plans'), 'GET');
            (new SpanCustomization([$failure], []))->apply($span, Request::create('/plans'), 'GET');
            $span->end();
            $data = $this->exporter->getSpans()[0];
            self::assertSame('GET /plans', $data->getName());
            self::assertSame('pro', $data->getAttributes()->get('app.plan'));
        } finally {
            $this->tearDownOTel();
        }
    }
}
