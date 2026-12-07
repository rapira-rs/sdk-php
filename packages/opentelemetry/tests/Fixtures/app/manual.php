<?php

declare(strict_types=1);

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;

require \dirname(__DIR__, 5) . '/vendor/autoload.php';

// The manual setup of the package README: a provider of the worker's own, the context taken from $_SERVER.
$tracer = TracerProvider::builder()
    ->addSpanProcessor(new SimpleSpanProcessor(new RapiraSpanExporter()))
    ->setSampler(new ParentBased(new AlwaysOnSampler()))
    ->build()
    ->getTracer('acceptance.manual', '1.0.0', 'https://opentelemetry.io/schemas/1.30.0', ['scope.tier' => 'web']);

$propagator = new MultiTextMapPropagator([TraceContextPropagator::getInstance(), BaggagePropagator::getInstance()]);

$handler = static function () use ($tracer, $propagator): void {
    $scope = $propagator->extract($_SERVER, HeadersGetter::instance())->activate();

    try {
        $span = $tracer->spanBuilder('manual.handle')
            ->setAttribute('url.path', $_SERVER['REQUEST_URI'] ?? '')
            ->setAttribute('order.id', 42)
            ->setAttribute('baggage.user', Baggage::getCurrent()->getValue('user'))
            ->addLink(SpanContext::create('aaaabbbbccccddddeeeeffff11112222', '9988776655443322'), ['link.reason' => 'retry'])
            ->startSpan();
        $spanScope = $span->activate();

        try {
            $tracer->spanBuilder('manual.db')
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setAttribute('db.system.name', 'postgresql')
                ->startSpan()
                ->addEvent('rows.fetched', ['rows' => 3])
                ->setStatus(StatusCode::STATUS_ERROR, 'deadlock')
                ->end();
        } finally {
            $spanScope->detach();
            $span->end();
        }
    } finally {
        $scope->detach();
    }

    \header('content-type: text/plain');
    echo 'manual: ', $_SERVER['REQUEST_URI'] ?? '', "\n";
};

while (\Rapira\handle_request($handler)) {
}
