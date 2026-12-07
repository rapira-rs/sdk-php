<?php

declare(strict_types=1);

namespace Rapira\Sdk\OpenTelemetry;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Trace as API;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use Rapira\OpenTelemetry\Scope;
use Rapira\OpenTelemetry\Trace\Event;
use Rapira\OpenTelemetry\Trace\Link;
use Rapira\OpenTelemetry\Trace\Span;
use Rapira\OpenTelemetry\Trace\SpanKind;
use Rapira\OpenTelemetry\Trace\Status;
use Rapira\OpenTelemetry\Trace\StatusCode;

/**
 * Exports finished, sampled spans from the OpenTelemetry PHP SDK to the Rapira host via {@see \Rapira\OpenTelemetry\export_span()}.
 */
final class RapiraSpanExporter implements SpanExporterInterface
{
    use LogsMessagesTrait;

    private bool $shutdown = false;

    /**
     * @param iterable<SpanDataInterface> $batch
     *
     * @return FutureInterface<bool>
     */
    #[\Override]
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if ($this->shutdown) {
            return new CompletedFuture(false);
        }

        $success = true;
        foreach ($batch as $span) {
            // Not rethrown: one span that fails to map must not cost the rest of the batch.
            try {
                $mapped = self::mapSpan($span);
            } catch (\Throwable $e) {
                self::logError('Failed to map span for export', ['exception' => $e, 'span' => $span->getName()]);
                $success = false;
                continue;
            }

            if ($mapped !== null) {
                \Rapira\OpenTelemetry\export_span($mapped);
            }
        }

        return new CompletedFuture($success);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->shutdown = true;

        return true;
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    private static function mapSpan(SpanDataInterface $span): ?Span
    {
        $context = $span->getContext();
        if (!$context->isValid() || !$context->isSampled()) {
            return null;
        }

        // The SDK never hands out empty ids: an invalid context carries all-zero ones.
        /** @var non-empty-string $traceId */
        $traceId = $span->getTraceId();
        /** @var non-empty-string $spanId */
        $spanId = $span->getSpanId();
        $parentContext = $span->getParentContext();
        /** @var non-empty-string|null $parentSpanId */
        $parentSpanId = $parentContext->isValid() ? $parentContext->getSpanId() : null;

        $scope = $span->getInstrumentationScope();
        $attributes = $span->getAttributes();
        $traceState = $context->getTraceState();

        return new Span(
            traceId: $traceId,
            spanId: $spanId,
            parentSpanId: $parentSpanId,
            name: $span->getName(),
            kind: self::mapKind($span->getKind()),
            startTime: \max(0, $span->getStartEpochNanos()),
            endTime: \max(0, $span->getEndEpochNanos()),
            scope: new Scope(
                name: $scope->getName(),
                version: $scope->getVersion(),
                schemaUrl: $scope->getSchemaUrl(),
                attributes: $scope->getAttributes()->toArray(),
            ),
            status: self::mapStatus($span->getStatus()),
            attributes: $attributes->toArray(),
            events: self::mapEvents($span->getEvents()),
            links: self::mapLinks($span->getLinks()),
            parentIsRemote: $parentSpanId !== null && $parentContext->isRemote(),
            traceState: $traceState !== null ? (string) $traceState : '',
            droppedAttributesCount: \max(0, $attributes->getDroppedAttributesCount()),
            droppedEventsCount: \max(0, $span->getTotalDroppedEvents()),
            droppedLinksCount: \max(0, $span->getTotalDroppedLinks()),
        );
    }

    private static function mapKind(int $kind): SpanKind
    {
        return match ($kind) {
            API\SpanKind::KIND_SERVER => SpanKind::Server,
            API\SpanKind::KIND_CLIENT => SpanKind::Client,
            API\SpanKind::KIND_PRODUCER => SpanKind::Producer,
            API\SpanKind::KIND_CONSUMER => SpanKind::Consumer,
            default => SpanKind::Internal,
        };
    }

    private static function mapStatus(StatusDataInterface $status): Status
    {
        $code = match ($status->getCode()) {
            API\StatusCode::STATUS_OK => StatusCode::Ok,
            API\StatusCode::STATUS_ERROR => StatusCode::Error,
            default => StatusCode::Unset,
        };

        return new Status($code, $status->getDescription());
    }

    /**
     * @param list<EventInterface> $events
     *
     * @return list<Event>
     */
    private static function mapEvents(array $events): array
    {
        $mapped = [];

        foreach ($events as $event) {
            $attributes = $event->getAttributes();
            $mapped[] = new Event(
                name: $event->getName(),
                time: \max(0, $event->getEpochNanos()),
                attributes: $attributes->toArray(),
                droppedAttributesCount: \max(0, $attributes->getDroppedAttributesCount()),
            );
        }

        return $mapped;
    }

    /**
     * @param list<LinkInterface> $links
     *
     * @return list<Link>
     */
    private static function mapLinks(array $links): array
    {
        $mapped = [];

        foreach ($links as $link) {
            $context = $link->getSpanContext();
            // All-zero ids of an invalid context are exported as they are; the contract allows them on a link.
            /** @var non-empty-string $traceId */
            $traceId = $context->getTraceId();
            /** @var non-empty-string $spanId */
            $spanId = $context->getSpanId();
            $traceState = $context->getTraceState();
            $attributes = $link->getAttributes();

            $mapped[] = new Link(
                traceId: $traceId,
                spanId: $spanId,
                traceFlags: $context->getTraceFlags() & 0xFF,
                isRemote: $context->isRemote(),
                traceState: $traceState !== null ? (string) $traceState : '',
                attributes: $attributes->toArray(),
                droppedAttributesCount: \max(0, $attributes->getDroppedAttributesCount()),
            );
        }

        return $mapped;
    }
}
