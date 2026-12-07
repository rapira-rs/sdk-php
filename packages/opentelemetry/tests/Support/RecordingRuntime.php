<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support;

use Rapira\Internal\Runtime;
use Rapira\OpenTelemetry\Trace\Span;

/**
 * Records spans handed to {@see \Rapira\OpenTelemetry\export_span()} outside a Rapira process.
 */
final class RecordingRuntime extends Runtime
{
    /** @var list<Span> */
    public array $spans = [];

    #[\Override]
    public function exportSpan(Span $span): void
    {
        $this->spans[] = $span;
    }
}
