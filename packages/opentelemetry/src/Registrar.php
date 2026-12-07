<?php

declare(strict_types=1);

namespace Rapira\Sdk\OpenTelemetry;

use OpenTelemetry\SDK\RegistrarInterface;
use OpenTelemetry\SDK\Registry;

/**
 * Registers the `rapira` span exporter factory with the OpenTelemetry SDK registry via SPI.
 */
final readonly class Registrar implements RegistrarInterface
{
    #[\Override]
    public function register(): void
    {
        Registry::registerSpanExporterFactory('rapira', RapiraSpanExporterFactory::class);
    }
}
