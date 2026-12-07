<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

/**
 * The span tree of one trace, parsed from the text of Trap's `get_trace`.
 *
 * Each span line ends with `id:<span id>`, nested under its parent by a 3-character `├─ ` / `└─ ` / `│  `
 * prefix per level; a root whose parent Trap has not received adds `parent:<span id>`. The lines below a
 * span, up to the next one, are its attributes (`key: value`), events (`• name`) and links
 * (`→ link <trace id>/<span id>`).
 */
final readonly class TraceTree
{
    /**
     * @param list<TraceSpan> $spans In the order of the tree.
     */
    private function __construct(
        public string $text,
        public array $spans,
    ) {}

    public static function parse(string $text): self
    {
        /** @var list<array{depth: int, id: string, name: string, kind: string|null, rest: string, parent: string|null, attributes: array<string, string>, events: list<string>, links: list<string>}> $raw */
        $raw = [];
        /** @var array<int, string> $stack span id at each depth */
        $stack = [];

        foreach (\preg_split('/\R/u', $text) ?: [] as $line) {
            if (\preg_match('/^(?<prefix>(?:[│ ]  )*(?:[├└]─ )?)(?<body>.+) id:(?<id>[0-9a-f]{16})(?: parent:(?<remote>[0-9a-f]{16}))?$/u', $line, $m) === 1) {
                $depth = \intdiv(\mb_strlen($m['prefix']), 3);
                \preg_match(
                    '/^(?<name>.+?)(?: (?<kind>SERVER|CLIENT|INTERNAL|PRODUCER|CONSUMER))? (?<duration>[\d.]+ ?\S+)(?<rest>.*)$/u',
                    $m['body'],
                    $b,
                ) === 1 or $b = ['name' => $m['body'], 'kind' => '', 'rest' => ''];

                $stack[$depth] = $m['id'];
                $raw[] = [
                    'depth' => $depth,
                    'id' => $m['id'],
                    'name' => $b['name'],
                    'kind' => $b['kind'] === '' ? null : $b['kind'],
                    'rest' => \trim($b['rest']),
                    'parent' => $depth > 0 ? ($stack[$depth - 1] ?? null) : (($m['remote'] ?? '') ?: null),
                    'attributes' => [],
                    'events' => [],
                    'links' => [],
                ];
                continue;
            }

            $last = \array_key_last($raw);
            if ($last === null) {
                continue;
            }

            $detail = \preg_replace('/^[│├└─\s]+/u', '', $line) ?? '';
            if (\str_starts_with($detail, '• ')) {
                # `• <name> +<offset> <attributes>`
                $raw[$last]['events'][] = \preg_replace('/ \+[\d.]+ ?\S+(?: .*)?$/u', '', \substr($detail, \strlen('• '))) ?? '';
            } elseif (\str_starts_with($detail, '→ link ')) {
                $raw[$last]['links'][] = \substr($detail, \strlen('→ link '));
            } elseif (\preg_match('/^(?<key>[^:\s]+): (?<value>.*)$/u', $detail, $a) === 1) {
                $raw[$last]['attributes'][$a['key']] = $a['value'];
            }
        }

        return new self($text, \array_map(
            static fn(array $s): TraceSpan => new TraceSpan(
                $s['id'],
                $s['name'],
                $s['kind'],
                $s['parent'],
                $s['rest'],
                $s['attributes'],
                $s['events'],
                $s['links'],
            ),
            $raw,
        ));
    }

    public function find(string $name): ?TraceSpan
    {
        foreach ($this->spans as $span) {
            if ($span->name === $name) {
                return $span;
            }
        }

        return null;
    }

    public function get(string $name): TraceSpan
    {
        return $this->find($name) ?? throw new \RuntimeException("no span `{$name}` in the trace:\n{$this->text}");
    }

    /**
     * @param non-empty-string $kind As Trap prints it, such as `SERVER`.
     */
    public function firstOfKind(string $kind): ?TraceSpan
    {
        foreach ($this->spans as $span) {
            if ($span->kind === $kind) {
                return $span;
            }
        }

        return null;
    }

    public function byId(string $id): ?TraceSpan
    {
        foreach ($this->spans as $span) {
            if ($span->id === $id) {
                return $span;
            }
        }

        return null;
    }
}
