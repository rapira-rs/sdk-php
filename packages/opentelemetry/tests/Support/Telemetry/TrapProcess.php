<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

use Psr\Log\LoggerInterface;

/**
 * A Buggregator Trap of the suite's own on one port, which takes OTLP over HTTP and answers MCP.
 */
final class TrapProcess
{
    /** @var resource|null */
    private $process = null;

    private ?string $log = null;

    /**
     * @param int<1, 65535> $port
     * @param LoggerInterface $channel Receives Trap's own output once it stops.
     */
    public function __construct(
        private readonly string $trapScript,
        private readonly int $port,
        private readonly LoggerInterface $channel,
        # Trap binds without SO_REUSEADDR: right after a previous run, the port waits out TIME_WAIT (60 s on Linux).
        private readonly float $readyTimeout = 90.0,
    ) {}

    public function start(): void
    {
        $this->log = \tempnam(\sys_get_temp_dir(), 'trap-');
        $env = ['TRAP_TCP_PORTS' => (string) $this->port, 'TRAP_MCP_PORT' => (string) $this->port] + \getenv();

        # Output to a file: a pipe nobody drains would block Trap once it fills.
        $process = \proc_open(
            [\PHP_BINARY, $this->trapScript, '--mcp', '-s'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']],
            $pipes,
            env_vars: $env,
            options: ['bypass_shell' => true],
        );
        \is_resource($process) or throw new \RuntimeException('cannot start Trap');
        $this->process = $process;

        $client = new TrapClient($this->port);
        $deadline = \microtime(true) + $this->readyTimeout;
        while (!$client->isReady()) {
            if (!\proc_get_status($process)['running'] || \microtime(true) > $deadline) {
                $output = (string) @\file_get_contents($this->log);
                $this->stop();
                throw new \RuntimeException("Trap did not answer on port {$this->port}:\n{$output}");
            }
            \usleep(200_000);
        }
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            \proc_terminate($this->process);
            \proc_close($this->process);
            $this->process = null;
        }

        if ($this->log !== null) {
            $output = \trim((string) @\file_get_contents($this->log));
            $output === '' or $this->channel->debug($output);
            @\unlink($this->log);
            $this->log = null;
        }
    }
}
