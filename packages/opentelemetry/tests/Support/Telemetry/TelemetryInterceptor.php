<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

use Psr\Log\LoggerInterface;
use Testo\Core\Context\TestInfo;
use Testo\Core\Context\TestResult;
use Testo\Pipeline\Attribute\InterceptorOptions;
use Testo\Pipeline\Middleware\TestRunInterceptor;

/**
 * Writes the span tree of every trace Trap received while a test ran into a Messenger channel, so the test's
 * own output shows what the host exported, whether it passed or not.
 */
#[InterceptorOptions(order: InterceptorOptions::ORDER_CLOSE_TO_TEST)]
final readonly class TelemetryInterceptor implements TestRunInterceptor
{
    public function __construct(
        private TrapClient $trap,
        private LoggerInterface $channel,
    ) {}

    #[\Override]
    public function runTest(TestInfo $info, callable $next): TestResult
    {
        try {
            $cursor = $this->trap->cursor();
        } catch (\RuntimeException) {
            return $next($info);
        }

        try {
            return $next($info);
        } finally {
            foreach ($this->trap->tracesSince($cursor) as $traceId => $tree) {
                $this->channel->info($tree, ['trace_id' => $traceId]);
            }
        }
    }
}
