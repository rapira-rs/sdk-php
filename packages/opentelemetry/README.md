<p align="center">
    <a href="https://rapira.rs"><picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-dark.svg">
        <img alt="Rapira" src="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-light.svg" style="width: 4in; display: block">
    </picture></a>
</p>

<p align="center"><b>rapira/opentelemetry</b> - OpenTelemetry PHP SDK exporter and header getter for Rapira</p>

<div align="center">

[![Documentation](https://img.shields.io/badge/Documentation-blue?style=for-the-badge&logo=gitbook&logoColor=white)](https://rapira.rs/docs/)
[![Sponsor](https://img.shields.io/static/v1?style=for-the-badge&label=&message=Sponsor&logo=githubsponsors&logoColor=white&color=%23EA4AAA)](https://rapira.rs/sponsor/)

</div>

<br />

> [!IMPORTANT]
> ## This is a read-only mirror.
>
> Active development happens in [**rapira-rs/sdk-php**](https://github.com/rapira-rs/sdk-php) under `packages/opentelemetry/`. Release automation synchronizes this repository from `sdk-php` on every release.
>
> File issues and pull requests in the [main monorepo](https://github.com/rapira-rs/sdk-php/issues), not here.

## About

Connects the official [OpenTelemetry PHP SDK](https://packagist.org/packages/open-telemetry/sdk) to [Rapira](https://rapira.rs/) native OTLP tracing:

- **`RapiraSpanExporter`** implements `SpanExporterInterface` and forwards finished, sampled spans to `Rapira\OpenTelemetry\export_span()`. The Rapira host batches and exports PHP spans together with its own server spans.
- **`Registrar`** registers `'rapira'` through `RegistrarInterface` so `OTEL_TRACES_EXPORTER=rapira` works with zero-code autoloading.
- **`HeadersGetter`** implements `ExtendedPropagationGetterInterface` for `$_SERVER` (`HTTP_*`), HTTP Dispatcher `$exchange->getRequest()->headers`, PSR-7 header arrays, and `Rapira\Grpc\Metadata`.

## Get Started

### Installation

```bash
composer require rapira/opentelemetry
```

## Usage

### Zero-code autoloading via worker pool environment

Configure `[http.pool.env]` or `[grpc.pool.env]` in `rapira.toml` so PHP workers enable OpenTelemetry SDK autoloading without changing `OTEL_TRACES_EXPORTER` on the Rust host process:

```toml
[http.pool.env]
OTEL_PHP_AUTOLOAD_ENABLED = "true"
OTEL_TRACES_EXPORTER = "rapira"
OTEL_PHP_TRACES_PROCESSOR = "simple"
OTEL_PROPAGATORS = "tracecontext,baggage"
OTEL_TRACES_SAMPLER = "parentbased_always_on"
OTEL_METRICS_EXPORTER = "none"
OTEL_LOGS_EXPORTER = "none"
```

Workers inherit the host's environment, and the host reads `OTEL_*` itself, so pin the variables whose host value is wrong for PHP:

- `OTEL_TRACES_EXPORTER = "rapira"` always: the SDK default, `otlp`, sends PHP spans past the host.
- `OTEL_PROPAGATORS = "tracecontext,baggage"`: PHP must read the `traceparent` the host passes on. With the host's `none`, every request starts a new trace. With `b3` or `jaeger`, PHP reads the client's original headers, which the host leaves unchanged, and its spans skip the host span and its sampling decision.
- `OTEL_TRACES_SAMPLER = "parentbased_always_on"`: the host's `traceidratio` would sample PHP's traces a second time.

`OTEL_SDK_DISABLED=true` on the host turns tracing off in PHP too. If you choose `parentbased_traceidratio` instead, the host's `OTEL_TRACES_SAMPLER_ARG` becomes its ratio, which applies only to traces PHP starts without a parent. Inheriting `OTEL_EXPORTER_OTLP_*` and `OTEL_BSP_*` is harmless. The span limits (`OTEL_SPAN_*`, `OTEL_ATTRIBUTE_*`, `OTEL_EVENT_ATTRIBUTE_COUNT_LIMIT`, `OTEL_LINK_ATTRIBUTE_COUNT_LIMIT`) are worth inheriting, because the host does not apply its own limits to spans from PHP.

`OTEL_SERVICE_NAME` and `OTEL_RESOURCE_ATTRIBUTES` on the PHP side have no effect: the Resource is the host's.

In Worker mode, touch `Globals` before the request loop. The SDK builds its providers on first use and registers a shutdown function that shuts them down. Rapira runs a shutdown function registered inside the handler at the end of that request, so a provider first used there stops exporting after the first request:

```php
use OpenTelemetry\API\Globals;

Globals::tracerProvider();

while (\Rapira\handle_request($handler)) {
}
```

### Manual tracer setup and propagation

Use `SimpleSpanProcessor`, `ParentBased`, and `HeadersGetter::instance()` in Classic, Worker, HTTP Dispatcher, or gRPC handlers:

```php
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;
use Rapira\Sdk\OpenTelemetry\RapiraSpanExporter;

$tracerProvider = TracerProvider::builder()
    ->addSpanProcessor(new SimpleSpanProcessor(new RapiraSpanExporter()))
    ->setSampler(new ParentBased(new AlwaysOnSampler()))
    ->build();

$tracer = $tracerProvider->getTracer('orders.db', '1.0.0');

// Pass $_SERVER (Classic/Worker), $exchange->getRequest()->headers (HTTP Dispatcher),
// or $call->getContext()->metadata (gRPC / gRPC-Web / Connect).
$parent = TraceContextPropagator::getInstance()->extract($_SERVER, HeadersGetter::instance());

$scope = $parent->activate();
try {
    $span = $tracer->spanBuilder('db.select.orders')
        ->setSpanKind(SpanKind::KIND_CLIENT)
        ->setAttribute('db.system.name', 'postgresql')
        ->setAttribute('order.id', 42)
        ->startSpan();
    try {
        // Run query or downstream request.
    } finally {
        $span->end();
    }
} finally {
    $scope->detach();
}
```

Use `ParentBased` (`parentbased_always_on`, `parentbased_always_off`, or `parentbased_traceidratio`) on the PHP side so PHP spans follow the host's `-01` or `-00` sampling decision automatically. Always use `SimpleSpanProcessor` (`OTEL_PHP_TRACES_PROCESSOR=simple`) because the Rapira host already runs a shared async `BatchSpanProcessor`.
