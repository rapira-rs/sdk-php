<?php

declare(strict_types=1);

use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\FinderConfig;

/**
 * Standalone config for running the `rapira/opentelemetry` package on its own.
 * The root {@see ../../testo.php} reuses {@see tests/suites.php}.
 */
return new ApplicationConfig(
    src: new FinderConfig(['src']),
    suites: require __DIR__ . '/tests/suites.php',
);
