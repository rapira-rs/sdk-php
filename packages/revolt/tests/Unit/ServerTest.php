<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\Revolt;

use Amp\CancelledException as AmpCancelledException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\LogLevel;
use Rapira\Sdk\Revolt\Cancellation;
use Rapira\Sdk\Revolt\CancelledException;
use Rapira\Sdk\Revolt\Server;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Rapira\Sdk\Tests\Support\ScriptedDispatcher;
use Rapira\Work;
use Revolt\EventLoop;
use Revolt\EventLoop\DriverFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(Server::class)]
final class ServerTest
{
    private bool $timedOut = false;

    #[BeforeTest]
    public function freshLoop(): void
    {
        EventLoop::setDriver((new DriverFactory())->create());
        // A regression that keeps the server on the loop fails the test instead of hanging the run.
        // Stopping rather than throwing leaves the driver swappable for the next test.
        EventLoop::unreference(EventLoop::delay(2, function (): void {
            $this->timedOut = true;
            EventLoop::getDriver()->stop();
        }));
    }

    /**
     * A failing AfterTest hook only prints a warning, so the check runs inside the test.
     */
    private function runLoop(): void
    {
        EventLoop::run();
        Assert::false($this->timedOut, 'The loop did not end in time.');
    }

    #[Test]
    public function testEveryUnitIsHandledAndTheLoopEndsAfterClose(): void
    {
        $exchanges = [FakeExchange::for('/a'), FakeExchange::for('/b'), FakeExchange::for('/c')];
        $server = new Server((new ScriptedDispatcher(...$exchanges))->close());

        $server->start(static function (Work $work): void {
            \assert($work instanceof Exchange);
            $work->writeBody($work->getRequest()->target);
        });
        $this->runLoop();

        Assert::same(\array_map(static fn(FakeExchange $e): string => $e->getBody(), $exchanges), ['/a', '/b', '/c']);
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testHandlersOverlap(): void
    {
        $log = [];
        $server = new Server((new ScriptedDispatcher(new FakeExchange(), new FakeExchange()))->close());

        $server->start(static function (Work $work) use (&$log): void {
            $log[] = 'start';
            self::sleep(0.01);
            $log[] = 'end';
        });
        $this->runLoop();

        Assert::same($log, ['start', 'start', 'end', 'end']);
    }

    #[Test]
    public function testTheLimitBoundsUnitsInFlight(): void
    {
        $inFlight = 0;
        $peak = 0;
        $server = new Server(
            (new ScriptedDispatcher(new FakeExchange(), new FakeExchange(), new FakeExchange()))->close(),
            limit: 2,
        );

        $server->start(static function () use (&$inFlight, &$peak): void {
            $peak = \max($peak, ++$inFlight);
            self::sleep(0.005);
            --$inFlight;
        });
        $this->runLoop();

        Assert::same($peak, 2);
    }

    #[Test]
    public function testAHostCancellationReachesTheHandler(): void
    {
        $exchange = new FakeExchange();
        $server = new Server((new ScriptedDispatcher($exchange))->close());
        $received = null;
        EventLoop::delay(0.01, $exchange->discard(...));

        $server->start(static function (Work $work, Cancellation $cancellation) use (&$received): void {
            $suspension = EventLoop::getSuspension();
            $cancellation->subscribe($suspension->resume(...));
            $received = $suspension->suspend();
        });
        $this->runLoop();

        Assert::instanceOf($received, CancelledException::class);
    }

    #[Test]
    public function testAHostCancellationReachesAUnitThatOutlivedItsHandler(): void
    {
        $exchange = new FakeExchange();
        $server = new Server((new ScriptedDispatcher($exchange))->close());
        $held = null;
        $received = null;
        EventLoop::delay(0.01, $exchange->discard(...));
        // Stands for the fiber the unit was handed to, which keeps the loop running.
        EventLoop::delay(0.1, static function (): void {});

        $server->start(static function (Work $work, Cancellation $cancellation) use (&$held, &$received): void {
            $held = $work;
            $cancellation->subscribe(static function (CancelledException $e) use (&$received): void {
                $received = $e;
            });
        });
        $this->runLoop();

        Assert::instanceOf($received, CancelledException::class);
    }

    #[Test]
    public function testAUnitOutlivingItsHandlerTakesASlotOfTheLimit(): void
    {
        $first = new FakeExchange();
        $finalizedFirstWhenSecondTaken = null;
        EventLoop::delay(0.02, static fn() => $first->writeBody('late'));

        $server = new Server((new ScriptedDispatcher($first, new FakeExchange()))->close(), limit: 1);
        $server->start(static function (Work $work) use ($first, &$finalizedFirstWhenSecondTaken): void {
            $work === $first or $finalizedFirstWhenSecondTaken = $first->isFinalized();
        });
        $this->runLoop();

        Assert::true($finalizedFirstWhenSecondTaken);
    }

    #[Test]
    public function testIdleWithNothingElseOnTheLoopWaitsInTheHost(): void
    {
        $dispatcher = new ScriptedDispatcher();
        $dispatcher->onPull = static function (ScriptedDispatcher $d): void {
            \count($d->receives) === 2 and $d->close();
        };

        (new Server($dispatcher))->start(static function (): void {});
        $this->runLoop();

        Assert::same($dispatcher->receives, [50_000, 50_000]);
        Assert::same($dispatcher->tryReceives, 0);
    }

    #[Test]
    public function testAUnitOutlivingItsHandlerKeepsTheServerPollingUntilFinalized(): void
    {
        $held = null;
        $dispatcher = new ScriptedDispatcher(new FakeExchange());
        $dispatcher->onPull = static function (ScriptedDispatcher $d) use (&$held): void {
            $d->tryReceives === 3 && !$held->isFinalized() and $held->writeBody('late');
            \count($d->receives) === 2 and $d->close();
        };

        (new Server($dispatcher))->start(static function (Exchange $exchange) use (&$held): void {
            $held = $exchange;
        });
        $this->runLoop();

        Assert::same($dispatcher->receives, [50_000, 50_000]);
        Assert::same($dispatcher->tryReceives, 3);
    }

    #[Test]
    public function testIdleBesideOtherCallbacksPollsInsteadOfWaiting(): void
    {
        $dispatcher = new ScriptedDispatcher();
        $other = EventLoop::repeat(0.001, static function (): void {});
        $dispatcher->onPull = static function (ScriptedDispatcher $d) use ($other): void {
            if ($d->tryReceives === 3) {
                $d->close();
                EventLoop::cancel($other);
            }
        };

        (new Server($dispatcher))->start(static function (): void {});
        $this->runLoop();

        Assert::same($dispatcher->receives, []);
        Assert::same($dispatcher->tryReceives, 3);
    }

    #[Test]
    public function testStopLetsTakenUnitsFinishAndTakesNoMore(): void
    {
        $dispatcher = new ScriptedDispatcher(new FakeExchange(), new FakeExchange());
        $server = new Server($dispatcher, limit: 1);
        $handled = 0;

        $server->start(static function () use (&$handled, &$server): void {
            $server->stop();
            self::sleep(0.005);
            ++$handled;
        });
        $this->runLoop();

        Assert::same($handled, 1);
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testAThrowingHandlerGoesToTheLoopErrorHandler(): void
    {
        $errors = [];
        EventLoop::setErrorHandler(static function (\Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $second = FakeExchange::for('/second');
        $server = new Server((new ScriptedDispatcher(FakeExchange::for('/first'), $second))->close());

        $server->start(static function (Work $work): void {
            \assert($work instanceof Exchange);
            $work->getRequest()->target === '/first' and throw new \RuntimeException('boom');
            $work->writeBody('ok');
        });
        $this->runLoop();

        Assert::same($errors, ['boom']);
        Assert::same($second->getBody(), 'ok');
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testAThrowingHandlerWithoutAnErrorHandlerIsLoggedAndOthersKeepRunning(): void
    {
        $runtime = (new FakeRuntime())->install();
        $second = FakeExchange::for('/second');
        $server = new Server((new ScriptedDispatcher(FakeExchange::for('/first'), $second))->close());

        try {
            $server->start(static function (Work $work): void {
                \assert($work instanceof Exchange);
                if ($work->getRequest()->target === '/first') {
                    throw new \RuntimeException('boom');
                }
                self::sleep(0.005);
                $work->writeBody('ok');
            });
            $this->runLoop();
        } finally {
            FakeRuntime::reset();
        }

        Assert::same($second->getBody(), 'ok');
        Assert::count($runtime->logs, 1);
        Assert::same($runtime->logs[0]['level'], LogLevel::Error);
        Assert::same($runtime->logs[0]['context']['exception']->getMessage(), 'boom');
    }

    #[Test]
    public function testAHandlerStoppingOnAGivenUpUnitIsNotReported(): void
    {
        $runtime = (new FakeRuntime())->install();
        $server = new Server((new ScriptedDispatcher(
            FakeExchange::for('/cancelled'),
            FakeExchange::for('/discarded'),
            FakeExchange::for('/amp'),
        ))->close());

        try {
            $server->start(static function (Work $work): void {
                \assert($work instanceof FakeExchange);
                $work->discard();
                throw match ($work->getRequest()->target) {
                    '/cancelled' => new CancelledException(),
                    '/discarded' => new WorkDiscardedException(),
                    default => new AmpCancelledException(new CancelledException()),
                };
            });
            $this->runLoop();
        } finally {
            FakeRuntime::reset();
        }

        Assert::same($runtime->logs, []);
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testCancellationExceptionsOverALiveUnitAreReported(): void
    {
        $runtime = (new FakeRuntime())->install();
        $server = new Server((new ScriptedDispatcher(
            FakeExchange::for('/cancelled'),
            FakeExchange::for('/discarded'),
            FakeExchange::for('/amp-ours'),
            FakeExchange::for('/amp-foreign'),
        ))->close());

        try {
            $server->start(static function (Work $work): void {
                \assert($work instanceof Exchange);
                throw match ($work->getRequest()->target) {
                    '/cancelled' => new CancelledException(),
                    '/discarded' => new WorkDiscardedException(),
                    '/amp-ours' => new AmpCancelledException(new CancelledException()),
                    default => new AmpCancelledException(new \RuntimeException('timeout')),
                };
            });
            $this->runLoop();
        } finally {
            FakeRuntime::reset();
        }

        Assert::count($runtime->logs, 4);
    }

    #[Test]
    public function testACancellationBeforeTheHandlerReturnsReachesSubscribers(): void
    {
        $received = null;
        $server = new Server((new ScriptedDispatcher(new FakeExchange()))->close());

        $server->start(static function (Work $work, Cancellation $cancellation) use (&$received): void {
            \assert($work instanceof FakeExchange);
            $cancellation->subscribe(static function (CancelledException $e) use (&$received): void {
                $received = $e;
            });
            $work->discard();
        });
        $this->runLoop();

        Assert::instanceOf($received, CancelledException::class);
    }

    #[Test]
    public function testACancellationIsSeenWithoutSuspending(): void
    {
        $seen = null;
        $server = new Server((new ScriptedDispatcher(new FakeExchange()))->close());

        $server->start(static function (Work $work, Cancellation $cancellation) use (&$seen): void {
            \assert($work instanceof FakeExchange);
            $before = $cancellation->isRequested();
            $work->discard();
            $seen = [$before, $cancellation->isRequested()];
        });
        $this->runLoop();

        Assert::same($seen, [false, true]);
    }

    #[Test]
    public function testAHostErrorWhileTakingUnitsClosesTheIntakeAndIsReported(): void
    {
        $errors = [];
        EventLoop::setErrorHandler(static function (\Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        $dispatcher = new ScriptedDispatcher(new FakeExchange());
        $dispatcher->onPull = static function (ScriptedDispatcher $d): void {
            $d->tryReceives === 1 and throw new \Error('host failure');
        };
        $handled = 0;

        $server = new Server($dispatcher);
        $server->start(static function () use (&$handled): void {
            ++$handled;
        });
        $this->runLoop();

        Assert::same($errors, ['host failure']);
        Assert::same($handled, 1);
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testTheLoopEndsWhileAUnitOutlivingItsHandlerIsStillHeld(): void
    {
        $held = null;
        $server = new Server((new ScriptedDispatcher(new FakeExchange()))->close());

        $server->start(static function (Work $work) use (&$held): void {
            $held = $work;
        });
        $this->runLoop();

        Assert::false($held->isFinalized());
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testStopBeforeTheLoopRunsTakesNothing(): void
    {
        $dispatcher = new ScriptedDispatcher(new FakeExchange());
        $server = new Server($dispatcher);
        $server->start(static function (): void {});

        $server->stop();
        $this->runLoop();

        Assert::same($dispatcher->receives, []);
        Assert::same($dispatcher->tryReceives, 0);
        Assert::false($server->isRunning());
    }

    #[Test]
    public function testPollingBacksOffWhileNothingArrives(): void
    {
        $dispatcher = new ScriptedDispatcher();
        $polls = [];
        $dispatcher->onPull = static function () use (&$polls): void {
            $polls[] = \hrtime(true) / 1e9;
        };
        $other = EventLoop::repeat(0.01, static function (): void {});
        EventLoop::delay(0.4, static function () use ($dispatcher, $other): void {
            $dispatcher->close();
            EventLoop::cancel($other);
        });

        (new Server($dispatcher))->start(static function (): void {});
        $this->runLoop();

        // 1, 2, 4 … 32 ms, then every 50 ms. Windows timers tick at about 15 ms, hence the slack.
        $gaps = [];
        for ($i = 1, $n = \count($polls); $i < $n; ++$i) {
            $gaps[] = $polls[$i] - $polls[$i - 1];
        }
        Assert::true($gaps[0] < 0.025);
        foreach (\array_slice($gaps, -3, 2) as $gap) {
            Assert::true($gap > 0.04 && $gap < 0.08);
        }
    }

    #[Test]
    public function testHttpTakesExchanges(): void
    {
        $exchange = FakeExchange::for('/typed');
        $server = Server::http(new FakeHttpDispatcher($exchange));

        $server->start(static function (Exchange $exchange): void {
            $exchange->writeBody('typed');
        });
        $this->runLoop();

        Assert::same($exchange->getBody(), 'typed');
    }

    #[Test]
    public function testStartingTwiceIsRefused(): void
    {
        $server = new Server((new ScriptedDispatcher())->close());
        $server->start(static function (): void {});

        Expect::exception(\LogicException::class);
        $server->start(static function (): void {});
    }

    #[Test]
    public function testALimitBelowOneIsRefused(): void
    {
        Expect::exception(\ValueError::class);
        new Server(new ScriptedDispatcher(), limit: 0);
    }

    private static function sleep(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn() => $suspension->resume());
        $suspension->suspend();
    }
}
