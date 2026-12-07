<?php

declare(strict_types=1);

namespace Rapira\Sdk\OpenTelemetry;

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

        foreach ($batch as $span) {
            $mapped = self::mapSpan($span);
            if ($mapped !== null) {
                \Rapira\OpenTelemetry\export_span($mapped);
            }
        }

        return new CompletedFuture(true);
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

        $traceId = $span->getTraceId();
        $spanId = $span->getSpanId();
        if ($traceId === '' || $spanId === '') {
            return null;
        }

        $parentContext = $span->getParentContext();
        $parentSpanId = $parentContext->isValid() ? $parentContext->getSpanId() : null;
        if ($parentSpanId === '') {
            $parentSpanId = null;
        }

        $scope = $span->getInstrumentationScope();
        $attributes = $span->getAttributes();
        $traceState = $context->getTraceState();
        [$links, $droppedLinksCount] = self::mapLinks($span->getLinks(), \max(0, $span->getTotalDroppedLinks()));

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
            links: $links,
            parentIsRemote: $parentSpanId !== null && $parentContext->isRemote(),
            traceState: $traceState !== null ? (string) $traceState : '',
            droppedAttributesCount: \max(0, $attributes->getDroppedAttributesCount()),
            droppedEventsCount: \max(0, $span->getTotalDroppedEvents()),
            droppedLinksCount: $droppedLinksCount,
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
     * @param int<0, max> $droppedLinks
     *
     * @return array{list<Link>, int<0, max>}
     */
    private static function mapLinks(array $links, int $droppedLinks): array
    {
        $mapped = [];
        $skipped = 0;

        foreach ($links as $link) {
            $context = $link->getSpanContext();
            $traceId = $context->getTraceId();
            $spanId = $context->getSpanId();
            if ($traceId === '' || $spanId === '') {
                ++$skipped;
                continue;
            }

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

        return [$mapped, \max(0, (int) ($droppedLinks + $skipped))];
    }
}
