<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support;

use Rapira\Dispatcher;
use Rapira\DispatcherInfo;
use Rapira\Exception\ClosedException;
use Rapira\Exception\TimeoutException;
use Rapira\Work;

/**
 * A {@see Dispatcher} that never waits: an empty open queue answers {@see receive()} with a timeout,
 * a closed and drained one throws {@see ClosedException} from both methods, as the host does.
 */
final class ScriptedDispatcher implements Dispatcher
{
    public int $tryReceives = 0;

    /** @var list<int> The timeout of every {@see receive()} call. */
    public array $receives = [];

    /** @var \Closure(self): void|null Runs at the start of both receiving methods. */
    public ?\Closure $onPull = null;

    /** @var list<Work> */
    private array $queue;

    private bool $closed = false;

    public function __construct(Work ...$work)
    {
        $this->queue = \array_values($work);
    }

    public function push(Work ...$work): self
    {
        \array_push($this->queue, ...\array_values($work));

        return $this;
    }

    public function close(): self
    {
        $this->closed = true;

        return $this;
    }

    #[\Override]
    public function name(): string
    {
        return 'scripted';
    }

    #[\Override]
    public function tryReceive(): ?Work
    {
        ++$this->tryReceives;
        ($this->onPull)?->__invoke($this);

        return $this->next();
    }

    #[\Override]
    public function receive(int $timeout = -1): Work
    {
        $this->receives[] = $timeout;
        ($this->onPull)?->__invoke($this);

        return $this->next() ?? throw new TimeoutException('Nothing queued.');
    }

    #[\Override]
    public function getInfo(): DispatcherInfo
    {
        throw new \LogicException('Not supported by the double.');
    }

    private function next(): ?Work
    {
        $work = \array_shift($this->queue);
        if ($work === null && $this->closed) {
            throw new ClosedException('Drained.');
        }

        return $work;
    }
}
