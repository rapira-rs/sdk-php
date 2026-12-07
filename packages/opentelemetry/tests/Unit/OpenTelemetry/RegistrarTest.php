<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\OpenTelemetry;

use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\ExporterFactory;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorFactory;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporterFactory;
use Rapira\Sdk\OpenTelemetry\Registrar;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Registrar::class)]
final class RegistrarTest
{
    #[Test]
    public function registersRapiraExporterInSdkRegistryAndEnvFactories(): void
    {
        $factory = Registry::spanExporterFactory('rapira');
        Assert::same($factory::class, RapiraSpanExporterFactory::class);
        Assert::same($factory->create()::class, RapiraSpanExporter::class);

        $prevExporter = \getenv('OTEL_TRACES_EXPORTER');
        $prevProcessor = \getenv('OTEL_PHP_TRACES_PROCESSOR');
        \putenv('OTEL_TRACES_EXPORTER=rapira');
        \putenv('OTEL_PHP_TRACES_PROCESSOR=simple');

        try {
            $exporter = (new ExporterFactory())->create();
            Assert::same($exporter !== null ? $exporter::class : null, RapiraSpanExporter::class);

            $processor = $exporter !== null ? (new SpanProcessorFactory())->create($exporter) : null;
            Assert::same($processor !== null ? $processor::class : null, SimpleSpanProcessor::class);
        } finally {
            \putenv($prevExporter === false ? 'OTEL_TRACES_EXPORTER' : "OTEL_TRACES_EXPORTER=$prevExporter");
            \putenv($prevProcessor === false ? 'OTEL_PHP_TRACES_PROCESSOR' : "OTEL_PHP_TRACES_PROCESSOR=$prevProcessor");
        }
    }
}
