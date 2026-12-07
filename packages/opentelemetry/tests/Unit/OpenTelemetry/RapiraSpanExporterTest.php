<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\Behavior\Internal\LogWriter\LogWriterInterface;
use OpenTelemetry\API\Trace as API;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScope;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Event as SdkEvent;
use OpenTelemetry\SDK\Trace\Link as SdkLink;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Psr\Log\LogLevel;
use Rapira\Internal\Double;
use Rapira\OpenTelemetry\Trace\SpanKind;
use Rapira\OpenTelemetry\Trace\StatusCode;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;
use Rapira\Sdk\Tests\Support\RecordingRuntime;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(RapiraSpanExporter::class)]
final class RapiraSpanExporterTest
{
    private const PARENT_TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT_SPAN_ID = '00f067aa0ba902b7';
    private const SPAN_ID = '1122334455667788';
    private const LINK_TRACE_ID = 'aaaabbbbccccddddeeeeffff11112222';
    private const LINK_SPAN_ID = '9988776655443322';

    #[Test]
    public function exportsRootChildAndDropsUnsampledViaSdkPipeline(): void
    {
        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);

        try {
            $provider = TracerProvider::builder()
                ->addSpanProcessor(new SimpleSpanProcessor(new RapiraSpanExporter()))
                ->setSampler(new ParentBased(new AlwaysOnSampler()))
                ->build();

            $tracer = $provider->getTracer(
                'app.service',
                '1.2.3',
                'https://opentelemetry.io/schemas/1.42.0',
                ['lib.tier' => 'web'],
            );

            // Root span must emit null parentSpanId instead of OpenTelemetry's 16-zero placeholder.
            $root = $tracer->spanBuilder('http.root')->startSpan();
            $root->end();

            // Sampled incoming W3C context must link parentSpanId and combine multi-value tracestate.
            $parentContext = TraceContextPropagator::getInstance()->extract(
                [
                    'traceparent' => ['00-' . self::PARENT_TRACE_ID . '-' . self::PARENT_SPAN_ID . '-01'],
                    'tracestate' => ['rojo=00f067aa0ba902b7', 'congo=t61rcWkgMzE'],
                ],
                HeadersGetter::instance(),
            );
            $parentScope = $parentContext->activate();

            try {
                $child = $tracer->spanBuilder('db.query')->startSpan();
                $child->end();
            } finally {
                $parentScope->detach();
            }

            // Unsampled incoming W3C context triggers ParentBased drop without exporting.
            $unsampledContext = TraceContextPropagator::getInstance()->extract(
                ['HTTP_TRACEPARENT' => '00-' . self::PARENT_TRACE_ID . '-' . self::PARENT_SPAN_ID . '-00'],
                HeadersGetter::instance(),
            );
            $unsampledScope = $unsampledContext->activate();

            try {
                $dropped = $tracer->spanBuilder('db.dropped')->startSpan();
                $dropped->end();
            } finally {
                $unsampledScope->detach();
            }

            Assert::same(\count($runtime->spans), 2);

            $exportedRoot = $runtime->spans[0];
            Assert::null($exportedRoot->parentSpanId);
            Assert::false($exportedRoot->parentIsRemote);
            Assert::same($exportedRoot->traceState, '');
            Assert::same($exportedRoot->name, 'http.root');
            Assert::same($exportedRoot->scope->name, 'app.service');
            Assert::same($exportedRoot->scope->version, '1.2.3');
            Assert::same($exportedRoot->scope->schemaUrl, 'https://opentelemetry.io/schemas/1.42.0');
            Assert::same($exportedRoot->scope->attributes, ['lib.tier' => 'web']);

            $exportedChild = $runtime->spans[1];
            Assert::same($exportedChild->traceId, self::PARENT_TRACE_ID);
            Assert::same($exportedChild->parentSpanId, self::PARENT_SPAN_ID);
            Assert::true($exportedChild->parentIsRemote);
            Assert::same($exportedChild->traceState, 'rojo=00f067aa0ba902b7,congo=t61rcWkgMzE');
            Assert::same($exportedChild->name, 'db.query');
        } finally {
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function mapsAllSpanKindsAndFallsBackToInternal(): void
    {
        $cases = [
            'internal' => ['sdkKind' => API\SpanKind::KIND_INTERNAL, 'want' => SpanKind::Internal],
            'server' => ['sdkKind' => API\SpanKind::KIND_SERVER, 'want' => SpanKind::Server],
            'client' => ['sdkKind' => API\SpanKind::KIND_CLIENT, 'want' => SpanKind::Client],
            'producer' => ['sdkKind' => API\SpanKind::KIND_PRODUCER, 'want' => SpanKind::Producer],
            'consumer' => ['sdkKind' => API\SpanKind::KIND_CONSUMER, 'want' => SpanKind::Consumer],
            'unknown falls back to internal' => ['sdkKind' => 99, 'want' => SpanKind::Internal],
        ];

        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $exporter = new RapiraSpanExporter();

        try {
            foreach ($cases as $name => $case) {
                $runtime->spans = [];
                $spanData = self::spanData(kind: $case['sdkKind']);

                Assert::true($exporter->export([$spanData])->await(), $name);
                Assert::same(\count($runtime->spans), 1, $name);
                Assert::same($runtime->spans[0]->kind, $case['want'], $name);
            }
        } finally {
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function mapsAllStatusCodesAndDescriptions(): void
    {
        $cases = [
            'unset drops description in StatusData::create' => [
                'status' => StatusData::create(API\StatusCode::STATUS_UNSET, 'ignored'),
                'wantCode' => StatusCode::Unset,
                'wantDescription' => '',
            ],
            'ok' => [
                'status' => StatusData::create(API\StatusCode::STATUS_OK),
                'wantCode' => StatusCode::Ok,
                'wantDescription' => '',
            ],
            'error preserves description' => [
                'status' => StatusData::create(API\StatusCode::STATUS_ERROR, 'db timeout'),
                'wantCode' => StatusCode::Error,
                'wantDescription' => 'db timeout',
            ],
        ];

        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $exporter = new RapiraSpanExporter();

        try {
            foreach ($cases as $name => $case) {
                $runtime->spans = [];
                $spanData = self::spanData(status: $case['status']);

                Assert::true($exporter->export([$spanData])->await(), $name);
                Assert::same(\count($runtime->spans), 1, $name);
                Assert::same($runtime->spans[0]->status->code, $case['wantCode'], $name);
                Assert::same($runtime->spans[0]->status->description, $case['wantDescription'], $name);
            }
        } finally {
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function mapsAttributesEventsLinksAndDroppedCountsFromSpanLimits(): void
    {
        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $logWriter = self::captureSdkLogs();

        try {
            $limits = (new SpanLimitsBuilder())
                ->setAttributeCountLimit(1)
                ->setEventCountLimit(1)
                ->setLinkCountLimit(1)
                ->setAttributePerEventCountLimit(1)
                ->setAttributePerLinkCountLimit(1)
                ->build();

            $provider = new TracerProvider(
                spanProcessors: new SimpleSpanProcessor(new RapiraSpanExporter()),
                sampler: new ParentBased(new AlwaysOnSampler()),
                spanLimits: $limits,
            );

            $tracer = $provider->getTracer('orders.worker');
            $linkedContext = SpanContext::createFromRemoteParent(
                self::LINK_TRACE_ID,
                self::LINK_SPAN_ID,
                TraceFlags::SAMPLED,
                new TraceState('vendor=1'),
            );

            $span = $tracer->spanBuilder('orders.process')
                ->setSpanKind(API\SpanKind::KIND_CONSUMER)
                ->setAttribute('kept', 'yes')
                ->setAttribute('dropped', 'no')
                ->addLink($linkedContext, ['link.kept' => 1, 'link.dropped' => 2])
                ->addLink(SpanContext::createFromRemoteParent(self::PARENT_TRACE_ID, self::PARENT_SPAN_ID))
                ->startSpan();

            $span->addEvent('event.kept', ['event.kept' => true, 'event.dropped' => false], 1_700_000_000_100);
            $span->addEvent('event.dropped');
            $span->setStatus(API\StatusCode::STATUS_OK);
            $span->end();

            Assert::same(\count($runtime->spans), 1);
            $exported = $runtime->spans[0];

            Assert::same($exported->kind, SpanKind::Consumer);
            Assert::same($exported->status->code, StatusCode::Ok);
            Assert::same($exported->attributes, ['kept' => 'yes']);
            Assert::same($exported->droppedAttributesCount, 1);

            Assert::same(\count($exported->events), 1);
            Assert::same($exported->events[0]->name, 'event.kept');
            Assert::same($exported->events[0]->time, 1_700_000_000_100);
            Assert::same($exported->events[0]->attributes, ['event.kept' => true]);
            Assert::same($exported->events[0]->droppedAttributesCount, 1);
            Assert::same($exported->droppedEventsCount, 1);

            Assert::same(\count($exported->links), 1);
            Assert::same($exported->links[0]->traceId, self::LINK_TRACE_ID);
            Assert::same($exported->links[0]->spanId, self::LINK_SPAN_ID);
            Assert::same($exported->links[0]->traceFlags, TraceFlags::SAMPLED);
            Assert::true($exported->links[0]->isRemote);
            Assert::same($exported->links[0]->traceState, 'vendor=1');
            Assert::same($exported->links[0]->attributes, ['link.kept' => 1]);
            Assert::same($exported->links[0]->droppedAttributesCount, 1);
            Assert::same($exported->droppedLinksCount, 1);

            Assert::same(\array_column($logWriter->records, 0), [LogLevel::WARNING]);
        } finally {
            Logging::reset();
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function clampsNegativesExportsZeroIdLinksAndSkipsUnsampledOrInvalid(): void
    {
        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $exporter = new RapiraSpanExporter();

        try {
            $unsampledContext = SpanContext::create(self::PARENT_TRACE_ID, self::SPAN_ID, TraceFlags::DEFAULT);
            $overflowFlagsLinkContext = self::customSpanContext(self::LINK_TRACE_ID, self::LINK_SPAN_ID, 0x1AB);

            $validEdgeSpan = self::spanData(
                startEpochNanos: -10,
                endEpochNanos: -5,
                attributes: new Attributes(['k' => 'v'], -3),
                events: [new SdkEvent('neg-event', -1, new Attributes([], -2))],
                links: [
                    // All-zero invalid context keeps 32-zero and 16-zero strings and exports as-is.
                    new SdkLink(SpanContext::getInvalid(), Attributes::create(['all_zero' => true])),
                    // Valid non-empty link clamps negative droppedAttributesCount and masks traceFlags & 0xFF.
                    new SdkLink($overflowFlagsLinkContext, new Attributes([], -5)),
                ],
                totalDroppedEvents: -4,
                totalDroppedLinks: -1,
            );

            $ok = $exporter->export([
                self::spanData(context: $unsampledContext),
                self::spanData(context: SpanContext::getInvalid()),
                $validEdgeSpan,
            ])->await();

            Assert::true($ok);
            Assert::same(\count($runtime->spans), 1);

            $exported = $runtime->spans[0];
            Assert::null($exported->parentSpanId);
            Assert::false($exported->parentIsRemote);
            Assert::same($exported->startTime, 0);
            Assert::same($exported->endTime, 0);
            Assert::same($exported->droppedAttributesCount, 0);
            Assert::same($exported->droppedEventsCount, 0);
            Assert::same($exported->events[0]->time, 0);
            Assert::same($exported->events[0]->droppedAttributesCount, 0);

            Assert::same(\count($exported->links), 2);
            Assert::same($exported->links[0]->traceId, '00000000000000000000000000000000');
            Assert::same($exported->links[0]->spanId, '0000000000000000');
            Assert::same($exported->links[0]->attributes, ['all_zero' => true]);
            Assert::same($exported->links[1]->traceId, self::LINK_TRACE_ID);
            Assert::same($exported->links[1]->spanId, self::LINK_SPAN_ID);
            Assert::same($exported->links[1]->traceFlags, 0xAB);
            Assert::same($exported->links[1]->droppedAttributesCount, 0);
            Assert::same($exported->droppedLinksCount, 0);
        } finally {
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function skipsSpanThatFailsToMapAndExportsRestOfBatch(): void
    {
        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $exporter = new RapiraSpanExporter();

        $failingAttributes = new class implements AttributesInterface, \IteratorAggregate {
            #[\Override]
            public function has(string $name): bool
            {
                return false;
            }

            #[\Override]
            public function get(string $name): mixed
            {
                return null;
            }

            #[\Override]
            public function getDroppedAttributesCount(): int
            {
                return 0;
            }

            #[\Override]
            public function toArray(): array
            {
                throw new \RuntimeException('broken attributes');
            }

            #[\Override]
            public function count(): int
            {
                return 0;
            }

            #[\Override]
            public function getIterator(): \Iterator
            {
                return new \EmptyIterator();
            }
        };

        $logWriter = self::captureSdkLogs();

        try {
            $ok = $exporter->export([
                self::spanData(name: 'broken', attributes: $failingAttributes),
                self::spanData(name: 'kept'),
            ])->await();

            Assert::false($ok);
            Assert::same(\count($runtime->spans), 1);
            Assert::same($runtime->spans[0]->name, 'kept');

            Assert::same(\count($logWriter->records), 1);
            [$level, , $context] = $logWriter->records[0];
            Assert::same($level, LogLevel::ERROR);
            Assert::same($context['span'], 'broken');
            Assert::instanceOf($context['exception'], \RuntimeException::class);
        } finally {
            Logging::reset();
            Double::setRuntime(null);
        }
    }

    #[Test]
    public function shutdownStopsExportAndForceFlushSucceeds(): void
    {
        $runtime = new RecordingRuntime();
        Double::setRuntime($runtime);
        $exporter = new RapiraSpanExporter();

        try {
            Assert::true($exporter->forceFlush());
            Assert::true($exporter->shutdown());
            Assert::false($exporter->export([self::spanData()])->await());
            Assert::same($runtime->spans, []);
        } finally {
            Double::setRuntime(null);
        }
    }

    /**
     * @param list<\OpenTelemetry\SDK\Trace\EventInterface> $events
     * @param list<\OpenTelemetry\SDK\Trace\LinkInterface> $links
     */
    private static function spanData(
        string $name = 'test.span',
        int $kind = API\SpanKind::KIND_INTERNAL,
        ?API\SpanContextInterface $context = null,
        ?API\SpanContextInterface $parentContext = null,
        ?StatusDataInterface $status = null,
        int $startEpochNanos = 1_000,
        int $endEpochNanos = 2_000,
        ?AttributesInterface $attributes = null,
        array $events = [],
        array $links = [],
        int $totalDroppedEvents = 0,
        int $totalDroppedLinks = 0,
    ): SpanDataInterface {
        $context ??= SpanContext::create(self::PARENT_TRACE_ID, self::SPAN_ID, TraceFlags::SAMPLED);
        $parentContext ??= SpanContext::getInvalid();
        $status ??= StatusData::unset();
        $attributes ??= Attributes::create([]);
        $scope = new InstrumentationScope('test.scope', null, null, Attributes::create([]));
        $resource = ResourceInfoFactory::emptyResource();

        return new class($name, $kind, $context, $parentContext, $status, $startEpochNanos, $endEpochNanos, $attributes, $events, $links, $scope, $resource, $totalDroppedEvents, $totalDroppedLinks, ) implements SpanDataInterface {
            /**
             * @param list<\OpenTelemetry\SDK\Trace\EventInterface> $events
             * @param list<\OpenTelemetry\SDK\Trace\LinkInterface> $links
             */
            public function __construct(
                private readonly string $name,
                private readonly int $kind,
                private readonly API\SpanContextInterface $context,
                private readonly API\SpanContextInterface $parentContext,
                private readonly StatusDataInterface $status,
                private readonly int $startEpochNanos,
                private readonly int $endEpochNanos,
                private readonly AttributesInterface $attributes,
                private readonly array $events,
                private readonly array $links,
                private readonly InstrumentationScopeInterface $scope,
                private readonly ResourceInfo $resource,
                private readonly int $totalDroppedEvents,
                private readonly int $totalDroppedLinks,
            ) {}

            #[\Override]
            public function getName(): string
            {
                return $this->name;
            }

            #[\Override]
            public function getKind(): int
            {
                return $this->kind;
            }

            #[\Override]
            public function getContext(): API\SpanContextInterface
            {
                return $this->context;
            }

            #[\Override]
            public function getParentContext(): API\SpanContextInterface
            {
                return $this->parentContext;
            }

            #[\Override]
            public function getTraceId(): string
            {
                return $this->context->getTraceId();
            }

            #[\Override]
            public function getSpanId(): string
            {
                return $this->context->getSpanId();
            }

            #[\Override]
            public function getParentSpanId(): string
            {
                return $this->parentContext->getSpanId();
            }

            #[\Override]
            public function getStatus(): StatusDataInterface
            {
                return $this->status;
            }

            #[\Override]
            public function getStartEpochNanos(): int
            {
                return $this->startEpochNanos;
            }

            #[\Override]
            public function getAttributes(): AttributesInterface
            {
                return $this->attributes;
            }

            #[\Override]
            public function getEvents(): array
            {
                return $this->events;
            }

            #[\Override]
            public function getLinks(): array
            {
                return $this->links;
            }

            #[\Override]
            public function getEndEpochNanos(): int
            {
                return $this->endEpochNanos;
            }

            #[\Override]
            public function hasEnded(): bool
            {
                return true;
            }

            #[\Override]
            public function getInstrumentationScope(): InstrumentationScopeInterface
            {
                return $this->scope;
            }

            #[\Override]
            public function getResource(): ResourceInfo
            {
                return $this->resource;
            }

            #[\Override]
            public function getTotalDroppedEvents(): int
            {
                return $this->totalDroppedEvents;
            }

            #[\Override]
            public function getTotalDroppedLinks(): int
            {
                return $this->totalDroppedLinks;
            }
        };
    }

    /**
     * Routes the SDK's log to the returned writer until `Logging::reset()`. Left on stderr, a warning stops
     * Infection's initial run, which takes any stderr output as a failure.
     *
     * @return object{records: list<array{string, string, array<array-key, mixed>}>}
     */
    private static function captureSdkLogs(): object
    {
        $writer = new class implements LogWriterInterface {
            /** @var list<array{string, string, array<array-key, mixed>}> */
            public array $records = [];

            #[\Override]
            public function write(mixed $level, string $message, array $context): void
            {
                $this->records[] = [(string) $level, $message, $context];
            }
        };
        Logging::setLogWriter($writer);

        return $writer;
    }

    private static function customSpanContext(string $traceId, string $spanId, int $traceFlags): API\SpanContextInterface
    {
        return new class($traceId, $spanId, $traceFlags) implements API\SpanContextInterface {
            public function __construct(
                private readonly string $traceId,
                private readonly string $spanId,
                private readonly int $traceFlags,
            ) {}

            #[\Override]
            public static function createFromRemoteParent(
                string $traceId,
                string $spanId,
                int $traceFlags = TraceFlags::DEFAULT,
                ?API\TraceStateInterface $traceState = null,
            ): API\SpanContextInterface {
                return SpanContext::getInvalid();
            }

            #[\Override]
            public static function getInvalid(): API\SpanContextInterface
            {
                return SpanContext::getInvalid();
            }

            #[\Override]
            public static function create(
                string $traceId,
                string $spanId,
                int $traceFlags = TraceFlags::DEFAULT,
                ?API\TraceStateInterface $traceState = null,
            ): API\SpanContextInterface {
                return SpanContext::getInvalid();
            }

            #[\Override]
            public function getTraceId(): string
            {
                return $this->traceId;
            }

            #[\Override]
            public function getTraceIdBinary(): string
            {
                return '';
            }

            #[\Override]
            public function getSpanId(): string
            {
                return $this->spanId;
            }

            #[\Override]
            public function getSpanIdBinary(): string
            {
                return '';
            }

            #[\Override]
            public function getTraceFlags(): int
            {
                return $this->traceFlags;
            }

            #[\Override]
            public function getTraceState(): ?API\TraceStateInterface
            {
                return null;
            }

            #[\Override]
            public function isValid(): bool
            {
                return true;
            }

            #[\Override]
            public function isRemote(): bool
            {
                return true;
            }

            #[\Override]
            public function isSampled(): bool
            {
                return ($this->traceFlags & TraceFlags::SAMPLED) === TraceFlags::SAMPLED;
            }
        };
    }
}
