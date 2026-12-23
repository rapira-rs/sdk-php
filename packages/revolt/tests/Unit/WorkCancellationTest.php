<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\Revolt;

use Rapira\Sdk\Revolt\CancelledException;
use Rapira\Sdk\Revolt\Internal\WorkCancellation;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Revolt\EventLoop;
use Revolt\EventLoop\DriverFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(WorkCancellation::class)]
final class WorkCancellationTest
{
    #[BeforeTest]
    public function freshLoop(): void
    {
        EventLoop::setDriver((new DriverFactory())->create());
    }

    #[Test]
    public function testSubscribersRunOnceOnTheLoop(): void
    {
        $cancellation = new WorkCancellation();
        $calls = [];
        $cancellation->subscribe(static function (CancelledException $e) use (&$calls): void {
            $calls[] = $e;
        });

        $cancellation->request();
        $cancellation->request();
        Assert::same($calls, []);
        EventLoop::run();

        Assert::count($calls, 1);
        Assert::true($cancellation->isRequested());
    }

    #[Test]
    public function testASubscriberAfterTheRequestStillRuns(): void
    {
        $cancellation = new WorkCancellation();
        $cancellation->request();
        $called = false;

        $cancellation->subscribe(static function () use (&$called): void {
            $called = true;
        });
        EventLoop::run();

        Assert::true($called);
    }

    #[Test]
    public function testAnUnsubscribedCallbackDoesNotRun(): void
    {
        $cancellation = new WorkCancellation();
        $called = false;
        $id = $cancellation->subscribe(static function () use (&$called): void {
            $called = true;
        });

        $cancellation->unsubscribe($id);
        $cancellation->request();
        EventLoop::run();

        Assert::false($called);
    }

    #[Test]
    public function testAHostCancelledUnitIsSeenOnTheNextCheck(): void
    {
        $exchange = new FakeExchange();
        $cancellation = new WorkCancellation($exchange);
        Assert::false($cancellation->isRequested());

        $exchange->discard();

        Expect::exception(CancelledException::class);
        $cancellation->throwIfRequested();
    }

    #[Test]
    public function testThrowIfRequestedPassesUntilTheRequest(): void
    {
        $cancellation = new WorkCancellation();
        $cancellation->throwIfRequested();
        Assert::false($cancellation->isRequested());

        $cancellation->request();
        Expect::exception(CancelledException::class);
        $cancellation->throwIfRequested();
    }
}
