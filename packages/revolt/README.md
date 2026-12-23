<p align="center">
    <a href="https://rapira.rs"><picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-dark.svg">
        <img alt="Rapira" src="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-light.svg" style="width: 4in; display: block">
    </picture></a>
</p>

<p align="center"><b>rapira/revolt</b> - Runs a Rapira dispatcher inside a Revolt event loop</p>

<div align="center">

[![Documentation](https://img.shields.io/badge/Documentation-blue?style=for-the-badge&logo=gitbook&logoColor=white)](https://rapira.rs/docs/)
[![Sponsor](https://img.shields.io/static/v1?style=for-the-badge&label=&message=Sponsor&logo=githubsponsors&logoColor=white&color=%23EA4AAA)](https://rapira.rs/sponsor/)

</div>

<br />

> [!IMPORTANT]
> ## This is a read-only mirror.
>
> Active development happens in [**rapira-rs/sdk-php**](https://github.com/rapira-rs/sdk-php) under `packages/revolt/`. Release automation synchronizes this repository from `sdk-php` on every release.
>
> File issues and pull requests in the [main monorepo](https://github.com/rapira-rs/sdk-php/issues), not here.

## About

Connects a Rapira [Dispatcher mode](https://rapira.rs/docs/dispatcher) worker to the
[Revolt](https://revolt.run/) event loop, the loop AMPHP and other async PHP libraries run on:

- **`Server`** takes units of work from a dispatcher and handles each in a fiber of its own, so
  requests waiting on non-blocking I/O overlap on one worker thread.
- **`Cancellation`** tells a handler that the host no longer wants its result: the client
  disconnected, the deadline passed. `AmpCancellation` passes it to amphp libraries.
- **`Http\BodyWriter`** streams a response body from a handler.

The handler sees only these types. How the server learns about new work, cancellations and room in a
response stream stays inside the package.

## Get Started

### Installation

```bash
composer require rapira/revolt
```

### Serving HTTP

```php
use Rapira\Http\Exchange;
use Rapira\Http\HttpDispatcher;
use Rapira\Sdk\Revolt\Cancellation;
use Rapira\Sdk\Revolt\Http\BodyWriter;
use Rapira\Sdk\Revolt\Server;
use Revolt\EventLoop;

$dispatcher = \Rapira\get_dispatcher();
\assert($dispatcher instanceof HttpDispatcher);

$server = Server::http($dispatcher);
$server->start(static function (Exchange $exchange, Cancellation $cancellation): void {
    $exchange->writeHead(200, ['content-type' => ['text/plain']]);

    $body = new BodyWriter($exchange);
    foreach (['one', 'two', 'three'] as $chunk) {
        $cancellation->throwIfRequested();
        $body->write("{$chunk}\n");
    }
    $body->end();
});

EventLoop::run();
```

`EventLoop::run()` returns once the host closes the dispatcher — at shutdown, after
`http.pool.max_requests` or on a reload — and every handler has returned. `$server->stop()` closes
the intake from the PHP side the same way.

Any other dispatcher works through the constructor: `new Server($dispatcher)` hands the handler the
dispatcher's own unit type.

### Handlers

- An exception a handler throws goes to the loop's error handler (`EventLoop::setErrorHandler()`),
  or to the Rapira log when none is set. Other handlers keep running either way. An exchange the
  handler left unfinalized is failed by the host. A handler may let `CancelledException` and
  `WorkDiscardedException` propagate out of a unit the host cancelled or closed: nobody waits for
  its outcome, so neither is reported. Over a live unit they are reported like any other exception.
- `isRequested()` and `throwIfRequested()` ask the host on every call, so they work in code that
  never suspends; `throwIfRequested()` throws `CancelledException`. `Cancellation::subscribe()` runs
  a callback on the loop once the host cancels the unit. A write into an exchange the host already
  closed throws `Rapira\Exception\WorkDiscardedException` either way.
- amphp libraries take an `Amp\Cancellation`: pass `new AmpCancellation($cancellation)` (needs
  `amphp/amp`), and a cancelled unit aborts their I/O too.
- `new Server($dispatcher, limit: 32)` bounds the units handled at once. The host never hands a
  worker more than 128.
- Blocking calls, such as a standard PDO query, block every fiber on the worker. Use non-blocking
  drivers, or the sequential `receive()` loop and more workers.

## How the server waits

- While no unit is in flight and nothing else is registered on the loop, the server waits inside
  the host's `receive()`, at no CPU cost. A unit its handler returned without finalizing, handed to
  another fiber, counts as in flight until it is finalized.
- Otherwise it polls with `tryReceive()` every 1 to 50 ms: often while units arrive, less often
  while they do not. Subscribed cancellation callbacks fire on the same tick, within 50 ms.
- Any referenced watcher counts as other work, and `EventLoop::onSignal()` and `repeat()` are
  referenced by default. An idle server beside them polls, and the first unit after a quiet spell
  can wait up to 50 ms. Unreference what should not keep the loop alive:
  `EventLoop::unreference(EventLoop::onSignal(\SIGTERM, $server->stop(...)))`.
- An error from the host while taking units closes the intake: the error goes where a handler's
  would, the units in flight finish, and `EventLoop::run()` returns.
- `BodyWriter::write()` blocks the worker thread, every fiber on it included, while the host's
  response stream to a slow client is full.
