<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

/**
 * A Trap MCP tool answered with an error, such as `get_trace` for a trace it has not received.
 */
final class TrapToolError extends \RuntimeException {}
