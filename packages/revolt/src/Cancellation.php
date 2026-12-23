<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt;

/**
 * Tells a handler that the host no longer wants the result of its unit: the deadline passed, the client
 * went away, the lease was lost. Requested once and never withdrawn.
 *
 * {@see isRequested()} and {@see throwIfRequested()} ask the host on every call, so a handler that never
 * suspends still sees a cancellation. Subscribed callbacks run only once the loop gets control. A unit
 * can still be closed between a check and a write, so a handler that must not write into a dead unit
 * catches {@see \Rapira\Exception\WorkDiscardedException}.
 */
interface Cancellation
{
    /**
     * The callback runs on the event loop once the cancellation is requested, or right away when it
     * already is.
     *
     * @param \Closure(CancelledException): void $callback
     *
     * @return non-empty-string Pass to {@see unsubscribe()}.
     */
    public function subscribe(\Closure $callback): string;

    /**
     * An unknown or already invoked id is ignored.
     */
    public function unsubscribe(string $id): void;

    public function isRequested(): bool;

    /**
     * @throws CancelledException
     */
    public function throwIfRequested(): void;
}
