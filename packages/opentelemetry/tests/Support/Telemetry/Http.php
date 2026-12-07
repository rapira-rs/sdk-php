<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

/**
 * Sends a request to the server under test and makes up the trace context a client would send with it.
 */
final class Http
{
    /**
     * @param non-empty-string $url
     * @param array<non-empty-string, string> $headers
     */
    public static function get(string $url, array $headers = []): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $body = @\file_get_contents($url, context: \stream_context_create([
            'http' => ['header' => $lines, 'timeout' => 5],
        ]));
        $body === false and throw new \RuntimeException("request failed: {$url}");

        return $body;
    }

    /**
     * @return non-empty-string 32 hex digits.
     */
    public static function traceId(): string
    {
        return \bin2hex(\random_bytes(16));
    }

    /**
     * @return non-empty-string 16 hex digits.
     */
    public static function spanId(): string
    {
        return \bin2hex(\random_bytes(8));
    }

    /**
     * @param non-empty-string $traceId
     * @param non-empty-string|null $parentId Random when null.
     *
     * @return non-empty-string
     */
    public static function traceparent(string $traceId, bool $sampled, ?string $parentId = null): string
    {
        return \sprintf('00-%s-%s-%s', $traceId, $parentId ?? self::spanId(), $sampled ? '01' : '00');
    }
}
