<?php

declare(strict_types=1);

namespace Rapira\Sdk\Revolt;

use Rapira\Dispatcher;
use Rapira\Exception\ClosedException;
use Rapira\Exception\TimeoutException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\Http\HttpDispatcher;
use Rapira\LogLevel;
use Rapira\Sdk\Revolt\Internal\WorkCancellation;
use Rapira\Work;
use Revolt\EventLoop;

use function Rapira\log;

/**
 * Feeds a dispatcher's units into the Revolt event loop, each handled in a fiber of its own.
 *
 * {@see start()} registers the server on the loop and returns; `EventLoop::run()` drives it. Once the
 * host closes the dispatcher, or {@see stop()} is called, no unit is taken any more, and the server
 * leaves the loop when the last handler returns.
 *
 * An exception a handler throws goes to the loop's error handler, or to the Rapira log when the loop has
 * none, and the other handlers keep running. A unit left unfinalized is failed by the host.
 * {@see CancelledException} and {@see WorkDiscardedException} go nowhere: the host already gave up on
 * the unit.
 *
 * An error from the dispatcher itself goes the same way and closes the intake for good: the handlers in
 * flight finish and the server leaves the loop, for the host to start a fresh worker.
 *
 * @template T of Work
 */
final class Server
{
    private const float MIN_INTERVAL = 0.001;
    private const float MAX_INTERVAL = 0.05;

    /** @var \Closure(T, Cancellation): void|null */
    private ?\Closure $handler = null;

    /** @var array<int, array{T, WorkCancellation}> */
    private array $active = [];

    /**
     * Units whose handler returned before finalizing them, held weakly: dropping one reports it to the host.
     * Until finalized, each still takes a slot of the limit and still learns of a cancellation.
     *
     * @var \WeakMap<Work, WorkCancellation>
     */
    private \WeakMap $unfinalized;

    private bool $intakeOpen = false;
    private ?string $timer = null;
    private bool $tickQueued = false;
    private float $interval = self::MIN_INTERVAL;

    /**
     * @param positive-int $limit Units handled at once. The host holds a worker to 128 unfinalized units
     *        whatever this says.
     *
     * @psalm-suppress DocblockTypeContradiction The range is checked for callers without Psalm.
     */
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly int $limit = 128,
    ) {
        $limit >= 1 or throw new \ValueError('The limit must be at least 1.');
        $this->unfinalized = new \WeakMap();
    }

    /**
     * @param positive-int $limit
     *
     * @return self<Exchange>
     *
     * @psalm-suppress InvalidReturnType, InvalidReturnStatement An HttpDispatcher hands out only exchanges.
     */
    public static function http(HttpDispatcher $dispatcher, int $limit = 128): self
    {
        return new self($dispatcher, $limit);
    }

    /**
     * @param \Closure(T, Cancellation): void $handler
     *
     * @throws \LogicException The server was started before.
     */
    public function start(\Closure $handler): void
    {
        $this->handler === null or throw new \LogicException('The server is already started.');

        $this->handler = $handler;
        $this->intakeOpen = true;
        $this->schedule(0);
    }

    /**
     * Stops taking units. Units already taken keep running to the end.
     */
    public function stop(): void
    {
        $this->intakeOpen = false;
        $this->active === [] and $this->leave();
    }

    /**
     * True from {@see start()} until the intake is closed and the last handler has returned. A unit that
     * outlived its handler does not count: it still learns of a cancellation, without holding the loop.
     */
    public function isRunning(): bool
    {
        return $this->intakeOpen || $this->active !== [];
    }

    private function tick(): void
    {
        $this->timer = null;
        $this->tickQueued = false;

        try {
            $this->step();
        } catch (\Throwable $e) {
            // The host failed in a way no retry fixes; stop honestly rather than leave the intake dead.
            $this->intakeOpen = false;
            $this->active === [] ? $this->leave() : $this->schedule(self::MAX_INTERVAL);
            self::raise($e, 'The dispatcher failed; the server stopped taking units.');
        }
    }

    private function step(): void
    {
        $this->propagateCancellations();

        if (!$this->intakeOpen) {
            $this->active === [] ? $this->leave() : $this->schedule(self::MAX_INTERVAL);
            return;
        }

        if ($this->active === [] && !$this->holdsUnfinalized() && !$this->loopHasOtherWork()) {
            $this->waitForWork();
            return;
        }

        $taken = $this->pull();
        $this->interval = $taken ? self::MIN_INTERVAL : \min($this->interval * 2.0, self::MAX_INTERVAL);
        $this->intakeOpen || $this->active !== [] ? $this->schedule($this->interval) : $this->leave();
    }

    /**
     * Nothing else can run on this thread, so blocking in the host costs no CPU and delays nobody.
     * Capped at {@see MAX_INTERVAL} anyway: an unreferenced watcher, such as an idle connection's, would
     * otherwise wait for the next unit.
     */
    private function waitForWork(): void
    {
        try {
            /** @var T $work */
            $work = $this->dispatcher->receive((int) (self::MAX_INTERVAL * 1_000_000.0));
            $this->begin($work);
            $this->pull();
        } catch (TimeoutException) {
        } catch (ClosedException) {
            $this->intakeOpen = false;
        }

        $this->interval = self::MIN_INTERVAL;
        $this->isRunning() ? $this->schedule(0) : $this->leave();
    }

    /**
     * @return bool Whether any unit was taken.
     */
    private function pull(): bool
    {
        $taken = false;
        try {
            while ($this->intakeOpen && \count($this->active) + \count($this->unfinalized) < $this->limit) {
                /** @var T|null $work */
                $work = $this->dispatcher->tryReceive();
                if ($work === null) {
                    break;
                }
                $this->begin($work);
                $taken = true;
            }
        } catch (ClosedException) {
            $this->intakeOpen = false;
        }

        return $taken;
    }

    /**
     * @param T $work
     */
    private function begin(Work $work): void
    {
        $handler = $this->handler;
        \assert($handler !== null);
        $cancellation = new WorkCancellation($work);
        $id = \spl_object_id($work);
        $this->active[$id] = [$work, $cancellation];

        // Revolt runs each callback in a fiber that may suspend, so the handler needs no fiber of its own.
        EventLoop::queue(function () use ($handler, $work, $cancellation, $id): void {
            try {
                $handler($work, $cancellation);
            } catch (\Throwable $e) {
                self::endedByHost($e, $work, $cancellation) or self::raise(
                    $e,
                    'A handler threw; the host fails its unit if it was left unfinalized.',
                );
            } finally {
                // A cancellation that finalized the unit before the next tick still reaches the subscribers.
                $cancellation->sync();
                $work->isFinalized() or $this->unfinalized[$work] = $cancellation;
                $this->finish($id);
            }
        });
    }

    /**
     * Without an error handler Revolt throws out of `EventLoop::run()`, ending every other handler on the
     * worker.
     */
    private static function raise(\Throwable $e, string $message): void
    {
        if (EventLoop::getErrorHandler() !== null) {
            throw $e;
        }

        log($message, LogLevel::Error, ['exception' => $e]);
    }

    /**
     * A unit the host cancelled or closed has nobody waiting for its outcome; a handler that stops on it
     * broke no rule. The same exception over a live unit is a bug and gets reported.
     */
    private static function endedByHost(\Throwable $e, Work $work, WorkCancellation $cancellation): bool
    {
        // An amphp library given an AmpCancellation throws Amp's exception with ours as the previous one.
        $e instanceof \Amp\CancelledException and $e = $e->getPrevious();

        return ($e instanceof CancelledException || $e instanceof WorkDiscardedException)
            && ($cancellation->isRequested() || $work->isFinalized());
    }

    private function finish(int $id): void
    {
        unset($this->active[$id]);

        if (!$this->isRunning()) {
            $this->leave();
        } elseif ($this->intakeOpen) {
            // A freed slot may be what the intake was waiting for.
            $this->interval = self::MIN_INTERVAL;
            $this->schedule(0);
        }
    }

    private function propagateCancellations(): void
    {
        foreach ($this->active as [, $cancellation]) {
            $cancellation->sync();
        }

        $finalized = [];
        foreach ($this->unfinalized as $work => $cancellation) {
            // The host finalizes a unit it cancels, so the cancellation goes out before the unit is dropped.
            $cancellation->sync();
            $work->isFinalized() and $finalized[] = $work;
        }
        foreach ($finalized as $work) {
            unset($this->unfinalized[$work]);
        }
    }

    /**
     * A unit can outlive its handler, handed to another fiber to finish. The host counts it against the
     * worker's 128 until it is finalized, and `receive()` throws `\Error` at that limit, so the server
     * only polls while such a unit is alive.
     */
    private function holdsUnfinalized(): bool
    {
        return \count($this->unfinalized) > 0;
    }

    /**
     * Revolt cancels a delay callback before invoking it, so the server's own timer is not counted.
     */
    private function loopHasOtherWork(): bool
    {
        foreach (EventLoop::getIdentifiers() as $id) {
            if (EventLoop::isEnabled($id) && EventLoop::isReferenced($id)) {
                return true;
            }
        }

        return false;
    }

    private function schedule(float $delay): void
    {
        // Handlers finishing in a burst each ask for an immediate tick; one is enough.
        if ($this->tickQueued) {
            return;
        }

        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
        }
        $this->timer = EventLoop::delay($delay, $this->tick(...));
        $this->tickQueued = $delay === 0.0;
    }

    /**
     * A unit still out with another fiber keeps an unreferenced timer, so its cancellation is still
     * delivered while that fiber runs, without holding the loop open for it.
     */
    private function leave(): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
        $this->tickQueued = false;

        if ($this->holdsUnfinalized()) {
            $this->timer = EventLoop::unreference(EventLoop::delay(self::MAX_INTERVAL, $this->tick(...)));
        }
    }
}
