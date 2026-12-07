<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\OpenTelemetry;

use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporterFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(RapiraSpanExporterFactory::class)]
final class RapiraSpanExporterFactoryTest
{
    #[Test]
    public function createsRapiraSpanExporter(): void
    {
        $exporter = (new RapiraSpanExporterFactory())->create();

        Assert::same($exporter::class, RapiraSpanExporter::class);
    }
}
