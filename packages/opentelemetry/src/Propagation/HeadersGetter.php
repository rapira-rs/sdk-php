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

        return \array_map(\strval(...), \array_keys($carrier));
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

        $serverKey = 'HTTP_' . \strtoupper(\str_replace('-', '_', $key));
        if (\array_key_exists($serverKey, $carrier)) {
            return self::normalizeValues($carrier[$serverKey]);
        }

        foreach (\array_keys($carrier) as $candidate) {
            if (\strcasecmp((string) $candidate, $key) === 0) {
                return self::normalizeValues($carrier[$candidate]);
            }
        }

        return [];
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
