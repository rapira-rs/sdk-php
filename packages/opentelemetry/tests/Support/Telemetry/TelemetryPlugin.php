<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

use Internal\Container\Container;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Rapira\Sdk\Testing\Testo\RunRapiraPlugin;
use Testo\Common\EventListenerCollector;
use Testo\Common\Messenger;
use Testo\Common\PluginConfigurator;
use Testo\Event\TestSuite\TestSuiteFinished;
use Testo\Event\TestSuite\TestSuiteStarting;
use Testo\Pipeline\InterceptorCollector;

/**
 * Sets a suite up for {@see RunRapira} cases whose host exports spans to a Trap of the suite's own.
 *
 * Goes beside {@see RunRapiraPlugin}, which provisions the host: when the suite starts, this one prepares the
 * environment the host inherits and starts Trap.
 */
final readonly class TelemetryPlugin implements PluginConfigurator
{
    /** The `[otel] endpoint` of Fixtures/app/rapira.toml. */
    public const TRAP_PORT = 18740;

    /** The span trees of each test's traces and Trap's own output. */
    public const CHANNEL = 'telemetry';

    /**
     * @param non-empty-string $trapScript
     * @param int<1, 65535> $trapPort Takes OTLP and MCP; the `[otel] endpoint` of the suite's `rapira.toml`.
     */
    public function __construct(
        private string $trapScript,
        private int $trapPort,
    ) {}

    #[\Override]
    public function configure(Container $container): void
    {
        $channel = $container->get(Messenger::class)->channel(self::CHANNEL);
        $trap = new TrapProcess($this->trapScript, $this->trapPort, $channel);
        $listeners = $container->get(EventListenerCollector::class);
        $container->get(InterceptorCollector::class)
            ->addInterceptor(new TelemetryInterceptor(new TrapClient($this->trapPort), $channel));

        $listeners->addListener(TestSuiteStarting::class, function () use ($trap): void {
            # The host inherits the environment of the tests: a short batch delay, so its spans reach Trap
            # within a test rather than 5 s later.
            \putenv('OTEL_BSP_SCHEDULE_DELAY=100');
            # `composer test` sets it, and the SDK skips its autoloading wherever it is set: in the workers too.
            \putenv('COMPOSER_DEV_MODE');
            # A Trap already on the port is used as is: started beforehand, it saves its boot on every run.
            (new TrapClient($this->trapPort))->isReady() or $trap->start();
        });
        $listeners->addListener(TestSuiteFinished::class, static fn() => $trap->stop());
    }
}
