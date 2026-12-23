<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt;

/**
 * Hands a unit's {@see Cancellation} to amphp libraries, which accept only `Amp\Cancellation`. Needs
 * `amphp/amp`.
 *
 * ```php
 * $response = $httpClient->request($request, new AmpCancellation($cancellation));
 * ```
 *
 * The Amp exception carries the original {@see CancelledException} as its previous one.
 */
final class AmpCancellation implements \Amp\Cancellation
{
    private ?\Amp\CancelledException $exception = null;

    public function __construct(
        private readonly Cancellation $cancellation,
    ) {}

    #[\Override]
    public function subscribe(\Closure $callback): string
    {
        return $this->cancellation->subscribe(function (CancelledException $e) use ($callback): void {
            $callback($this->convert($e));
        });
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        $this->cancellation->unsubscribe($id);
    }

    #[\Override]
    public function isRequested(): bool
    {
        return $this->cancellation->isRequested();
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        try {
            $this->cancellation->throwIfRequested();
        } catch (CancelledException $e) {
            throw $this->convert($e);
        }
    }

    private function convert(CancelledException $e): \Amp\CancelledException
    {
        return $this->exception ??= new \Amp\CancelledException($e);
    }
}
