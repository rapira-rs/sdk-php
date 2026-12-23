<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt;

final class CancelledException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The host no longer wants the result of this unit of work.');
    }
}
