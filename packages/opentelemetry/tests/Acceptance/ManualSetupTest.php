<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Rapira\Sdk\Tests\Support\Telemetry\Http;
use Rapira\Sdk\Tests\Support\Telemetry\TelemetryPlugin;
use Rapira\Sdk\Tests\Support\Telemetry\TraceTree;
use Rapira\Sdk\Tests\Support\Telemetry\TrapClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * PHP spans of the README's manual setup reach the OTLP backend through the host, inside the host's trace.
 */
#[RunRapira(mode: Mode::Worker, worker: 'manual.php', address: self::ADDRESS, readyTimeout: 30.0)]
#[Covers(RapiraSpanExporter::class)]
#[Covers(HeadersGetter::class)]
final class ManualSetupTest
{
    private const ADDRESS = '127.0.0.1:18741';

    #[Test]
    public function phpSpansJoinTheHostTraceWithTheirData(): void
    {
        $traceId = Http::traceId();
        $clientSpanId = Http::spanId();

        Http::get('http://' . self::ADDRESS . '/orders', [
            'traceparent' => Http::traceparent($traceId, sampled: true, parentId: $clientSpanId),
            'baggage' => 'user=alice',
        ]);

        $trace = self::trap()->waitForTrace(
            $traceId,
            static fn(TraceTree $t): bool => $t->find('manual.db') !== null && $t->firstOfKind('SERVER') !== null,
        );

        $server = $trace->firstOfKind('SERVER');
        Assert::notNull($server, $trace->text);
        $handle = $trace->get('manual.handle');
        $db = $trace->get('manual.db');

        // The Resource is the host's: PHP sets none.
        Assert::string($trace->text)->contains('service rapira-otel-acceptance');

        Assert::same($server->parentId, $clientSpanId, $trace->text);
        Assert::same($handle->parentId, $server->id, $trace->text);
        Assert::same($handle->attributes['url.path'] ?? null, '"/orders"', $trace->text);
        Assert::same($handle->attributes['order.id'] ?? null, '42', $trace->text);
        // Baggage the client sent passes the host unchanged and is read from $_SERVER.
        Assert::same($handle->attributes['baggage.user'] ?? null, '"alice"', $trace->text);
        Assert::same($handle->links, ['aaaabbbbccccddddeeeeffff11112222/9988776655443322'], $trace->text);

        Assert::same($db->parentId, $handle->id, $trace->text);
        Assert::same($db->kind, 'CLIENT', $trace->text);
        Assert::same($db->attributes['db.system.name'] ?? null, '"postgresql"', $trace->text);
        Assert::same($db->events, ['rows.fetched'], $trace->text);
        Assert::string($db->details)->contains('deadlock');
    }

    #[Test]
    public function unsampledRequestExportsNothing(): void
    {
        $unsampled = Http::traceId();
        $sampled = Http::traceId();

        Http::get('http://' . self::ADDRESS . '/unsampled', ['traceparent' => Http::traceparent($unsampled, sampled: false)]);
        Http::get('http://' . self::ADDRESS . '/sampled', ['traceparent' => Http::traceparent($sampled, sampled: true)]);

        // The sampled request, sent later, has been exported: the unsampled one would have been by now too.
        self::trap()->waitForTrace($sampled, static fn(TraceTree $t): bool => $t->find('manual.db') !== null);

        Assert::null(self::trap()->getTrace($unsampled));
    }

    private static function trap(): TrapClient
    {
        return new TrapClient(TelemetryPlugin::TRAP_PORT);
    }
}
