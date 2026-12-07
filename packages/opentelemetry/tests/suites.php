<?php

declare(strict_types=1);

use Internal\Path;
use Rapira\Sdk\Tests\Support\Telemetry\TelemetryPlugin;
use Testo\Application\Config\FinderConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;

/**
 * Test suites for the `rapira/opentelemetry` package, merged into the root {@see testo.php}.
 *
 * The acceptance suite downloads the nightly rapira build and boots it with a Trap of its own, so it runs
 * deliberately rather than as part of a fast unit run.
 */
return [
    new SuiteConfig(
        name: 'OpenTelemetry: Unit',
        location: new FinderConfig(
            include: [__DIR__ . '/Unit'],
        ),
    ),
    new SuiteConfig(
        name: 'OpenTelemetry: Acceptance',
        location: new FinderConfig(
            include: [__DIR__ . '/Acceptance'],
        ),
        plugins: SuitePlugins::with(new TelemetryPlugin(
            binary: Path::create(\dirname(__DIR__) . '/runtime/nightly/' . (\PHP_OS_FAMILY === 'Windows' ? 'rapira.exe' : 'rapira')),
            workingDirectory: Path::create(__DIR__ . '/Fixtures/app'),
            trapScript: Path::create(\dirname(__DIR__, 3) . '/vendor/bin/trap'),
            trapPort: TelemetryPlugin::TRAP_PORT,
        )),
    ),
];
