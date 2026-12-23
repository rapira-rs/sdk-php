<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt\Internal;

use Rapira\Sdk\Revolt\Cancellation;
use Rapira\Sdk\Revolt\CancelledException;
use Rapira\Work;
use Revolt\EventLoop;

/**
 * @internal
 */
final class WorkCancellation implements Cancellation
{
    private ?CancelledException $exception = null;

    /** @var array<non-empty-string, \Closure(CancelledException): void> */
    private array $callbacks = [];

    private int $nextId = 0;

    /** @var \WeakReference<Work>|null Weak, so a handler dropping its unit still reports the loss. */
    private readonly ?\WeakReference $work;

    public function __construct(?Work $work = null)
    {
        $this->work = $work === null ? null : \WeakReference::create($work);
    }

    public function request(): void
    {
        if ($this->exception !== null) {
            return;
        }

        $this->exception = $exception = new CancelledException();
        $callbacks = $this->callbacks;
        $this->callbacks = [];
        foreach ($callbacks as $callback) {
            EventLoop::queue($callback, $exception);
        }
    }

    /**
     * Requests the cancellation if the host has cancelled the unit.
     */
    public function sync(): void
    {
        $this->exception === null && $this->work?->get()?->isCancelled() === true and $this->request();
    }

    #[\Override]
    public function subscribe(\Closure $callback): string
    {
        $this->sync();
        $id = 'c' . ++$this->nextId;
        if ($this->exception !== null) {
            EventLoop::queue($callback, $this->exception);
        } else {
            $this->callbacks[$id] = $callback;
        }

        return $id;
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        unset($this->callbacks[$id]);
    }

    #[\Override]
    public function isRequested(): bool
    {
        $this->sync();

        return $this->exception !== null;
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        $this->sync();
        if ($this->exception !== null) {
            throw $this->exception;
        }
    }
}
