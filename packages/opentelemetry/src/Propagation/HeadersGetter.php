<?php

declare(strict_types=1);

namespace Rapira\Sdk\OpenTelemetry\Propagation;

use OpenTelemetry\Context\Propagation\ExtendedPropagationGetterInterface;
use Rapira\Grpc\Metadata;

/**
 * Extracts propagation headers across all Rapira carrier shapes: `$_SERVER`, HTTP Dispatcher header arrays, PSR-7 header arrays, and {@see Metadata}.
 */
final class HeadersGetter implements ExtendedPropagationGetterInterface
{
    private static ?self $instance = null;

    private function __construct() {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function keys(mixed $carrier): array
    {
        if ($carrier instanceof Metadata) {
            $carrier = $carrier->entries;
        }

        if (!\is_array($carrier)) {
            return [];
        }

        $keys = \array_map(\strval(...), \array_keys($carrier));
        if (!self::isServerArray($carrier)) {
            return $keys;
        }

        // Propagators that scan keys by prefix (Jaeger `uberctx-*`) expect header names, not `HTTP_UBERCTX_*`.
        $headers = [];
        foreach ($keys as $key) {
            if (\str_starts_with($key, 'HTTP_')) {
                $headers[] = \strtolower(\str_replace('_', '-', \substr($key, 5)));
            }
        }

        return $headers;
    }

    #[\Override]
    public function get(mixed $carrier, string $key): ?string
    {
        $values = $this->getAll($carrier, $key);

        return $values === [] ? null : \implode(',', $values);
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getAll(mixed $carrier, string $key): array
    {
        if ($key === '') {
            return [];
        }

        if ($carrier instanceof Metadata) {
            return $carrier->values($key);
        }

        if (!\is_array($carrier)) {
            return [];
        }

        return self::arrayValues($carrier, $key);
    }

    /**
     * @param array<array-key, mixed> $carrier
     *
     * @return list<string>
     */
    private static function arrayValues(array $carrier, string $key): array
    {
        if (\array_key_exists($key, $carrier)) {
            return self::normalizeValues($carrier[$key]);
        }

        # Before the `HTTP_*` fallback: a PSR-7 array keeps the header's own casing, and its `Traceparent`
        # is the header asked for, unlike an unrelated `HTTP_TRACEPARENT` entry beside it.
        foreach (\array_keys($carrier) as $candidate) {
            if (\strcasecmp((string) $candidate, $key) === 0) {
                return self::normalizeValues($carrier[$candidate]);
            }
        }

        $serverKey = 'HTTP_' . \strtoupper(\str_replace('-', '_', $key));
        if (\array_key_exists($serverKey, $carrier)) {
            return self::normalizeValues($carrier[$serverKey]);
        }

        return [];
    }

    /**
     * Tells `$_SERVER` from a header array: only the former carries `REQUEST_METHOD` or `HTTP_*` keys.
     *
     * @param array<array-key, mixed> $carrier
     */
    private static function isServerArray(array $carrier): bool
    {
        if (\array_key_exists('REQUEST_METHOD', $carrier)) {
            return true;
        }

        foreach (\array_keys($carrier) as $key) {
            if (\str_starts_with((string) $key, 'HTTP_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function normalizeValues(mixed $value): array
    {
        if (\is_string($value)) {
            return [$value];
        }

        if (\is_array($value)) {
            return \array_values(\array_filter($value, \is_string(...)));
        }

        return [];
    }
}
