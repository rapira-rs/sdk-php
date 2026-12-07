<?php

declare(strict_types=1);

use OpenTelemetry\API\Globals;
use Rapira\Sdk\OpenTelemetry\Propagation\HeadersGetter;

require \dirname(__DIR__, 5) . '/vendor/autoload.php';

// Zero-code setup: the SDK builds the provider and propagators from the OTEL_* of rapira.toml's [http.pool.env],
// and finds the `rapira` exporter through the package's Registrar.
// Built on first use, with a shutdown function that shuts the provider down. Not inside the handler: there that
// function would run at the end of the first request, and every later span would be dropped.
Globals::tracerProvider();

$handler = static function (): void {
    $scope = Globals::propagator()->extract($_SERVER, HeadersGetter::instance())->activate();

    try {
        Globals::tracerProvider()
            ->getTracer('acceptance.autoload')
            ->spanBuilder('autoload.handle')
            ->setAttribute('url.path', $_SERVER['REQUEST_URI'] ?? '')
            ->startSpan()
            ->end();
    } finally {
        $scope->detach();
    }

    \header('content-type: text/plain');
    echo 'autoload: ', $_SERVER['REQUEST_URI'] ?? '', "\n";
};

while (\Rapira\handle_request($handler)) {
}
