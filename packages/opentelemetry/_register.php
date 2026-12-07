<?php

declare(strict_types=1);

use Nevay\SPI\ServiceLoader;
use OpenTelemetry\SDK\RegistrarInterface;
use Rapira\Sdk\OpenTelemetry\Registrar;

ServiceLoader::register(RegistrarInterface::class, Registrar::class);
