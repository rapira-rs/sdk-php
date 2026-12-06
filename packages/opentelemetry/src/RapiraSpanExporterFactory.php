<?php

declare(strict_types=1);

namespace Rapira\Sdk\OpenTelemetry;

use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Instantiates {@see RapiraSpanExporter} when `OTEL_TRACES_EXPORTER=rapira` is active.
 */
final readonly class RapiraSpanExporterFactory implements SpanExporterFactoryInterface
{
    #[\Override]
    public function create(): SpanExporterInterface
    {
        return new RapiraSpanExporter();
    }
}
