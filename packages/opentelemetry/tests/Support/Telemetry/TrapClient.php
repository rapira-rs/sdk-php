<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

/**
 * Reads the traces a Trap has received through its MCP endpoint: stateless JSON-RPC `tools/call` over HTTP.
 */
final readonly class TrapClient
{
    /**
     * @param int<1, 65535> $port
     */
    public function __construct(
        private int $port,
    ) {}

    public function isReady(): bool
    {
        try {
            $this->call('list_traces', ['limit' => 1]);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Polls the trace until $until accepts it: its spans arrive in batches of the host's exporter.
     *
     * @param non-empty-string $traceId
     * @param callable(TraceTree): bool $until
     */
    public function waitForTrace(string $traceId, callable $until, float $timeout = 15.0): TraceTree
    {
        $deadline = \microtime(true) + $timeout;
        $last = null;

        do {
            $text = $this->getTrace($traceId);
            if ($text !== null) {
                $last = TraceTree::parse($text);
                if ($until($last)) {
                    return $last;
                }
            }
            \usleep(200_000);
        } while (\microtime(true) < $deadline);

        throw new \RuntimeException(\sprintf(
            "trace %s did not reach the expected shape in %.0f s; last seen:\n%s\nall traces Trap holds:\n%s",
            $traceId,
            $timeout,
            $last?->text ?? '(none)',
            \json_encode($this->call('list_traces', ['limit' => 100]), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        ));
    }

    /**
     * @param non-empty-string $traceId
     *
     * @return string|null The span tree as text, null while Trap has no span of the trace.
     */
    public function getTrace(string $traceId): ?string
    {
        try {
            $result = $this->call('get_trace', ['id' => $traceId]);
        } catch (TrapToolError) {
            return null;
        }

        return \is_string($result) ? $result : null;
    }

    /**
     * @param array<non-empty-string, mixed> $arguments
     *
     * @return array<array-key, mixed>|string `structuredContent` of a tool that returns an object, else its text.
     *
     * @throws TrapToolError The tool answered with an error.
     * @throws \RuntimeException Trap did not answer.
     */
    public function call(string $tool, array $arguments = []): array|string
    {
        $request = \json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ], \JSON_THROW_ON_ERROR);

        $response = @\file_get_contents("http://127.0.0.1:{$this->port}/mcp", context: \stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json",
                'content' => $request,
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]));
        $response === false and throw new \RuntimeException("Trap does not answer on port {$this->port}");

        /** @var array{result?: array{isError?: bool, structuredContent?: array<array-key, mixed>, content?: list<array{text?: string}>}, error?: array{message?: string}} $data */
        $data = \json_decode($response, true, flags: \JSON_THROW_ON_ERROR);
        isset($data['error']) and throw new \RuntimeException("{$tool}: " . ($data['error']['message'] ?? $response));

        $result = $data['result'] ?? [];
        $text = $result['content'][0]['text'] ?? '';
        ($result['isError'] ?? false) and throw new TrapToolError("{$tool}: {$text}");

        return $result['structuredContent'] ?? $text;
    }
}
