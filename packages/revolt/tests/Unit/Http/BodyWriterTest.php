<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Unit\Revolt\Http;

use Rapira\Sdk\Revolt\Http\BodyWriter;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(BodyWriter::class)]
final class BodyWriterTest
{
    #[Test]
    public function testWritesKeepTheResponseOpenUntilEnd(): void
    {
        $exchange = new FakeExchange();
        $writer = new BodyWriter($exchange);

        $writer->write('a');
        $writer->write('b');
        Assert::false($exchange->isFinalized());

        $writer->end('c');
        Assert::same($exchange->chunks, ['a', 'b', 'c']);
        Assert::true($exchange->isFinalized());
    }
}
