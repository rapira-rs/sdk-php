<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\Revolt;

use Amp\CancelledException as AmpCancelledException;
use Rapira\Sdk\Revolt\AmpCancellation;
use Rapira\Sdk\Revolt\CancelledException;
use Rapira\Sdk\Revolt\Internal\WorkCancellation;
use Revolt\EventLoop;
use Revolt\EventLoop\DriverFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(AmpCancellation::class)]
final class AmpCancellationTest
{
    #[BeforeTest]
    public function freshLoop(): void
    {
        EventLoop::setDriver((new DriverFactory())->create());
    }

    #[Test]
    public function testSubscribersGetAnAmpExceptionWrappingTheOriginal(): void
    {
        $source = new WorkCancellation();
        $amp = new AmpCancellation($source);
        $received = [];
        $amp->subscribe(static function (AmpCancelledException $e) use (&$received): void {
            $received[] = $e;
        });

        Assert::false($amp->isRequested());
        $source->request();
        EventLoop::run();

        Assert::true($amp->isRequested());
        Assert::count($received, 1);
        Assert::instanceOf($received[0]->getPrevious(), CancelledException::class);
    }

    #[Test]
    public function testAnUnsubscribedCallbackDoesNotRun(): void
    {
        $source = new WorkCancellation();
        $amp = new AmpCancellation($source);
        $called = false;
        $id = $amp->subscribe(static function () use (&$called): void {
            $called = true;
        });

        $amp->unsubscribe($id);
        $source->request();
        EventLoop::run();

        Assert::false($called);
    }

    #[Test]
    public function testThrowIfRequestedThrowsTheSameAmpExceptionEachTime(): void
    {
        $source = new WorkCancellation();
        $amp = new AmpCancellation($source);
        $amp->throwIfRequested();

        $source->request();
        $thrown = [];
        for ($i = 0; $i < 2; ++$i) {
            try {
                $amp->throwIfRequested();
            } catch (AmpCancelledException $e) {
                $thrown[] = $e;
            }
        }

        Assert::count($thrown, 2);
        Assert::same($thrown[0], $thrown[1]);
        Assert::instanceOf($thrown[0]->getPrevious(), CancelledException::class);
    }
}
