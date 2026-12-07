<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporterFactory;
use Rapira\Sdk\OpenTelemetry\Registrar;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Rapira\Sdk\Tests\Support\Telemetry\Http;
use Rapira\Sdk\Tests\Support\Telemetry\TelemetryPlugin;
use Rapira\Sdk\Tests\Support\Telemetry\TraceTree;
use Rapira\Sdk\Tests\Support\Telemetry\TrapClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The zero-code setup of the README: `OTEL_TRACES_EXPORTER=rapira` from the pool environment selects the exporter.
 */
#[RunRapira(mode: Mode::Worker, worker: 'autoload.php', address: self::ADDRESS, readyTimeout: 30.0)]
#[Covers(Registrar::class)]
#[Covers(RapiraSpanExporterFactory::class)]
final class AutoloadSetupTest
{
    private const ADDRESS = '127.0.0.1:18742';

    #[Test]
    public function autoloadedSdkExportsThroughTheHost(): void
    {
        $traceId = Http::traceId();

        $body = Http::get('http://' . self::ADDRESS . '/autoload', [
            'traceparent' => Http::traceparent($traceId, sampled: true),
        ]);

        // The pool environment reached the worker and the SDK built a recording provider from it.
        Assert::string($body)->contains('provider: OpenTelemetry\SDK\Trace\TracerProvider', $body);
        Assert::string($body)->contains('recording: yes', $body);

        $trace = (new TrapClient(TelemetryPlugin::TRAP_PORT))->waitForTrace(
            $traceId,
            static fn(TraceTree $t): bool => $t->find('autoload.handle') !== null && $t->firstOfKind('SERVER') !== null,
        );

        $server = $trace->firstOfKind('SERVER');
        Assert::notNull($server);
        $handle = $trace->get('autoload.handle');
        Assert::same($handle->parentId, $server->id);
        Assert::same($handle->attributes['url.path'] ?? null, '"/autoload"');
    }
}
