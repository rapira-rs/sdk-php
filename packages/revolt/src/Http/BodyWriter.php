<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt\Http;

use Rapira\Http\Exchange;

/**
 * Streams a response body from a handler fiber. The head is written on the exchange itself.
 *
 * A write may suspend the calling fiber until the host's response stream has room. On hosts that offer
 * no non-blocking write it blocks the whole worker thread instead, every fiber on it included.
 */
final class BodyWriter
{
    public function __construct(
        private readonly Exchange $exchange,
    ) {}

    /**
     * @throws \Rapira\Exception\WorkDiscardedException The host closed the exchange first.
     */
    public function write(string $chunk): void
    {
        $this->exchange->writeBody($chunk, eos: false);
    }

    /**
     * Ends the response and finalizes the exchange.
     *
     * @throws \Rapira\Exception\WorkDiscardedException The host closed the exchange first.
     */
    public function end(string $chunk = ''): void
    {
        $this->exchange->writeBody($chunk);
    }
}
