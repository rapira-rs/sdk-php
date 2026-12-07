<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

use Internal\Container\Container;
use Internal\Path;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Rapira\Sdk\Testing\Testo\Internal\RapiraServer;
use Testo\Common\EventListenerCollector;
use Testo\Common\Messenger;
use Testo\Common\PluginConfigurator;
use Testo\Event\TestSuite\TestSuiteFinished;
use Testo\Event\TestSuite\TestSuiteStarting;
use Testo\Pipeline\InterceptorCollector;

/**
 * Sets a suite up for {@see RunRapira} cases whose host exports spans to a Trap of the suite's own.
 *
 * Takes the place of `RunRapiraPlugin`, which would provision a stable release without span export: binds
 * {@see RapiraServer} itself and, when the suite starts, provisions the nightly binary and starts Trap.
 */
final readonly class TelemetryPlugin implements PluginConfigurator
{
    /** The `[otel] endpoint` of Fixtures/app/rapira.toml. */
    public const TRAP_PORT = 18740;

    /** The span trees of each test's traces and Trap's own output. */
    public const CHANNEL = 'telemetry';

    /**
     * @param int<1, 65535> $trapPort Takes OTLP and MCP; the `[otel] endpoint` of the suite's `rapira.toml`.
     * @param non-empty-string $phpVersion
     */
    public function __construct(
        private Path $binary,
        private Path $workingDirectory,
        private Path $trapScript,
        private int $trapPort,
        private string $phpVersion = '8.5',
    ) {}

    #[\Override]
    public function configure(Container $container): void
    {
        $messenger = $container->get(Messenger::class);
        $channel = $messenger->channel(self::CHANNEL);
        $trap = new TrapProcess((string) $this->trapScript, $this->trapPort, $channel);
        $listeners = $container->get(EventListenerCollector::class);
        $container->get(InterceptorCollector::class)
            ->addInterceptor(new TelemetryInterceptor(new TrapClient($this->trapPort), $channel));

        $listeners->addListener(TestSuiteStarting::class, function () use ($messenger, $trap): void {
            (new NightlyRapira($this->binary, $this->phpVersion, $messenger->channel('dload')))->ensure();
            # The host inherits the environment of the tests: a short batch delay, so its spans reach Trap
            # within a test rather than 5 s later.
            \putenv('OTEL_BSP_SCHEDULE_DELAY=100');
            # `composer test` sets it, and the SDK skips its autoloading wherever it is set: in the workers too.
            \putenv('COMPOSER_DEV_MODE');
            # A Trap already on the port is used as is: started beforehand, it saves its boot on every run.
            (new TrapClient($this->trapPort))->isReady() or $trap->start();
        });
        $listeners->addListener(TestSuiteFinished::class, static fn() => $trap->stop());

        $container->set(new RapiraServer($this->binary, $this->workingDirectory));
    }
}
