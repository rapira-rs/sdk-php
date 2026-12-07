<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use Rapira\Grpc\Metadata;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(HeadersGetter::class)]
final class HeadersGetterTest
{
    private const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const SPAN_ID = '00f067aa0ba902b7';
    private const SAMPLED_TRACEPARENT = '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01';
    private const UNSAMPLED_TRACEPARENT = '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00';

    #[Test]
    public function extractsSingleAndCombinedValuesAcrossRapiraCarriers(): void
    {
        $getter = HeadersGetter::instance();

        $cases = [
            'dispatcher lowercase list single value' => [
                'carrier' => ['traceparent' => [self::SAMPLED_TRACEPARENT]],
                'key' => 'traceparent',
                'wantGet' => self::SAMPLED_TRACEPARENT,
                'wantAll' => [self::SAMPLED_TRACEPARENT],
            ],
            'dispatcher lowercase multi-value tracestate joins with comma' => [
                'carrier' => ['tracestate' => ['rojo=00f067aa0ba902b7', 'congo=t61rcWkgMzE']],
                'key' => 'tracestate',
                'wantGet' => 'rojo=00f067aa0ba902b7,congo=t61rcWkgMzE',
                'wantAll' => ['rojo=00f067aa0ba902b7', 'congo=t61rcWkgMzE'],
            ],
            'psr7 mixed-case header filters non-string entries' => [
                'carrier' => ['TraceState' => ['k1=v1', 123, 'k2=v2']],
                'key' => 'tracestate',
                'wantGet' => 'k1=v1,k2=v2',
                'wantAll' => ['k1=v1', 'k2=v2'],
            ],
            'psr7 mixed-case header wins over an HTTP_ entry' => [
                'carrier' => ['Traceparent' => [self::SAMPLED_TRACEPARENT], 'HTTP_TRACEPARENT' => ['invalid']],
                'key' => 'traceparent',
                'wantGet' => self::SAMPLED_TRACEPARENT,
                'wantAll' => [self::SAMPLED_TRACEPARENT],
            ],
            'classic or worker $_SERVER reads HTTP_ header name' => [
                'carrier' => [
                    'REQUEST_TIME' => 1_700_000_000,
                    'HTTP_TRACEPARENT' => self::SAMPLED_TRACEPARENT,
                    'HTTP_TRACESTATE' => 'rojo=1,congo=2',
                ],
                'key' => 'traceparent',
                'wantGet' => self::SAMPLED_TRACEPARENT,
                'wantAll' => [self::SAMPLED_TRACEPARENT],
            ],
            'classic or worker $_SERVER converts hyphens to underscores' => [
                'carrier' => [
                    'HTTP_X_TRACE_ID' => 'custom-123',
                ],
                'key' => 'x-trace-id',
                'wantGet' => 'custom-123',
                'wantAll' => ['custom-123'],
            ],
            'grpc metadata reads case-insensitively and joins multi-value entries' => [
                'carrier' => new Metadata([
                    'traceparent' => [self::SAMPLED_TRACEPARENT],
                    'tracestate' => ['rojo=1', 'congo=2'],
                ]),
                'key' => 'TraceState',
                'wantGet' => 'rojo=1,congo=2',
                'wantAll' => ['rojo=1', 'congo=2'],
            ],
            'empty header value list returns null and empty list' => [
                'carrier' => ['tracestate' => []],
                'key' => 'tracestate',
                'wantGet' => null,
                'wantAll' => [],
            ],
            'missing key returns null and empty list' => [
                'carrier' => new Metadata(['traceparent' => [self::SAMPLED_TRACEPARENT]]),
                'key' => 'tracestate',
                'wantGet' => null,
                'wantAll' => [],
            ],
            'empty key returns null and empty list' => [
                'carrier' => ['' => 'ignored'],
                'key' => '',
                'wantGet' => null,
                'wantAll' => [],
            ],
            'non-string server scalar returns null and empty list' => [
                'carrier' => ['HTTP_TRACEPARENT' => 42],
                'key' => 'traceparent',
                'wantGet' => null,
                'wantAll' => [],
            ],
            'unsupported object carrier returns null and empty list' => [
                'carrier' => new \stdClass(),
                'key' => 'traceparent',
                'wantGet' => null,
                'wantAll' => [],
            ],
        ];

        foreach ($cases as $name => $case) {
            Assert::same($getter->get($case['carrier'], $case['key']), $case['wantGet'], $name);
            Assert::same($getter->getAll($case['carrier'], $case['key']), $case['wantAll'], $name);
        }
    }

    #[Test]
    public function listsCarrierKeysAcrossSupportedAndUnsupportedInputs(): void
    {
        $getter = HeadersGetter::instance();

        $cases = [
            'array keeps stringified keys' => [
                'carrier' => ['traceparent' => ['v'], 0 => 'zero'],
                'want' => ['traceparent', '0'],
            ],
            '$_SERVER lists only HTTP_* as header names' => [
                'carrier' => [
                    'REQUEST_METHOD' => 'GET',
                    'SCRIPT_NAME' => '/index.php',
                    'HTTP_TRACEPARENT' => self::SAMPLED_TRACEPARENT,
                    'HTTP_UBERCTX_USER_ID' => '42',
                    'CONTENT_TYPE' => 'text/plain',
                ],
                'want' => ['traceparent', 'uberctx-user-id'],
            ],
            '$_SERVER without REQUEST_METHOD is recognized by HTTP_* keys' => [
                'carrier' => ['HTTP_TRACEPARENT' => self::SAMPLED_TRACEPARENT, 'SCRIPT_NAME' => '/index.php'],
                'want' => ['traceparent'],
            ],
            '$_SERVER without headers lists nothing' => [
                'carrier' => ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'],
                'want' => [],
            ],
            'grpc metadata returns entry keys' => [
                'carrier' => new Metadata(['traceparent' => [self::SAMPLED_TRACEPARENT], '123' => ['num']]),
                'want' => ['traceparent', '123'],
            ],
            'unsupported carrier returns empty list' => [
                'carrier' => null,
                'want' => [],
            ],
        ];

        foreach ($cases as $name => $case) {
            Assert::same($getter->keys($case['carrier']), $case['want'], $name);
        }
    }

    #[Test]
    public function readsEveryKeyListedForServerArray(): void
    {
        $getter = HeadersGetter::instance();
        $server = [
            'REQUEST_METHOD' => 'GET',
            'HTTP_TRACEPARENT' => self::SAMPLED_TRACEPARENT,
            'HTTP_UBERCTX_USER_ID' => '42',
        ];

        $values = [];
        foreach ($getter->keys($server) as $key) {
            $values[$key] = $getter->get($server, $key);
        }

        Assert::same($values, ['traceparent' => self::SAMPLED_TRACEPARENT, 'uberctx-user-id' => '42']);
    }

    #[Test]
    public function propagatesW3cContextWithTraceContextPropagator(): void
    {
        $propagator = TraceContextPropagator::getInstance();
        $getter = HeadersGetter::instance();

        $cases = [
            'worker $_SERVER sampled with tracestate' => [
                'carrier' => [
                    'HTTP_TRACEPARENT' => self::SAMPLED_TRACEPARENT,
                    'HTTP_TRACESTATE' => 'rojo=00f067aa0ba902b7',
                ],
                'wantValid' => true,
                'wantSampled' => true,
                'wantTraceState' => 'rojo=00f067aa0ba902b7',
            ],
            'dispatcher unsampled traceparent' => [
                'carrier' => [
                    'traceparent' => [self::UNSAMPLED_TRACEPARENT],
                ],
                'wantValid' => true,
                'wantSampled' => false,
                'wantTraceState' => '',
            ],
            'grpc metadata sampled with multi-line tracestate' => [
                'carrier' => new Metadata([
                    'traceparent' => [self::SAMPLED_TRACEPARENT],
                    'tracestate' => ['rojo=1', 'congo=2'],
                ]),
                'wantValid' => true,
                'wantSampled' => true,
                'wantTraceState' => 'rojo=1,congo=2',
            ],
        ];

        foreach ($cases as $name => $case) {
            $context = $propagator->extract($case['carrier'], $getter);
            $spanContext = Span::fromContext($context)->getContext();

            Assert::same($spanContext->isValid(), $case['wantValid'], $name);
            Assert::same($spanContext->getTraceId(), self::TRACE_ID, $name);
            Assert::same($spanContext->getSpanId(), self::SPAN_ID, $name);
            Assert::same($spanContext->isSampled(), $case['wantSampled'], $name);
            Assert::same((string) $spanContext->getTraceState(), $case['wantTraceState'], $name);
        }
    }
}
