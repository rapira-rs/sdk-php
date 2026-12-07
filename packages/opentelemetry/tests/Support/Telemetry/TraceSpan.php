<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

/**
 * One span of a {@see TraceTree}, as Trap prints it.
 */
final readonly class TraceSpan
{
    /**
     * @param string|null $kind `SERVER`, `CLIENT`, … as printed; null when Trap prints none.
     * @param string|null $parentId For a root of the tree, the parent Trap has not received; null for a root span.
     * @param string $details The rest of the span line after its duration, such as `ERROR: <description>`.
     * @param array<string, string> $attributes Values as printed: strings JSON-quoted, numbers bare.
     * @param list<string> $events Event names.
     * @param list<string> $links `<trace id>/<span id>` of each link.
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $kind,
        public ?string $parentId,
        public string $details,
        public array $attributes,
        public array $events,
        public array $links,
    ) {}
}
