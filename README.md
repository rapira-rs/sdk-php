<p align="center">
    <a href="https://rapira.rs"><picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-dark.svg">
        <img alt="Rapira" src="https://raw.githubusercontent.com/rapira-rs/.github/main/resources/logo-bg-light.svg" style="width: 4in; display: block">
    </picture></a>
</p>

<p align="center">PHP SDK for the Rapira application server</p>

<div align="center">

[![Documentation](https://img.shields.io/badge/Documentation-blue?style=for-the-badge&logo=gitbook&logoColor=white)](https://rapira.rs/docs/)
[![Sponsor](https://img.shields.io/static/v1?style=for-the-badge&label=&message=Sponsor&logo=githubsponsors&logoColor=white&color=%23EA4AAA)](https://rapira.rs/sponsor/)

[![Psalm Level](https://shepherd.dev/github/rapira-rs/sdk-php/level.svg)](https://shepherd.dev/github/rapira-rs/sdk-php)
[![Type Coverage](https://shepherd.dev/github/rapira-rs/sdk-php/coverage.svg)](https://shepherd.dev/github/rapira-rs/sdk-php)
[![Codecov](https://codecov.io/gh/rapira-rs/sdk-php/branch/1.x/graph/badge.svg)](https://app.codecov.io/gh/rapira-rs/sdk-php/tree/1.x)

</div>

<br />

An SDK for building PHP applications and tooling on top of [Rapira](https://rapira.rs/). It collects the
shared building blocks that frameworks and their Rapira bridges keep re-implementing — PSR-7 request
factories, reusable wrappers and helpers, API clients, and testing utilities.

This repository is a **development monorepo**: it is not published itself. Each building block ships as
its own package under `packages/*`, split out to a dedicated repository and installed on its own:

| Package | Namespace | What it provides |
|---|---|---|
| [`rapira/http`](packages/http) | `Rapira\Sdk\Http` | PSR-7 server-request factories for every Rapira run mode (SAPI and dispatcher). |
| [`rapira/opentelemetry`](packages/opentelemetry) | `Rapira\Sdk\OpenTelemetry` | Connects the [OpenTelemetry PHP SDK](https://packagist.org/packages/open-telemetry/sdk) to Rapira's tracing: a span exporter that hands PHP spans to the host, so they join the host's traces, and a propagation getter for every Rapira request carrier. |
| [`rapira/revolt`](packages/revolt) | `Rapira\Sdk\Revolt` | Runs a dispatcher inside the [Revolt](https://revolt.run/) event loop: a fiber per unit of work, cancellation from the host, response body streaming. |
| [`rapira/testing`](packages/testing) | `Rapira\Sdk\Testing` | Provisions the `rapira` binary for a suite and runs a live `rapira serve` process around your test cases, so tests exercise the app over a real socket. Ships a [Testo](https://github.com/php-testo/testo) adapter. |

## Get Started

### Installation

Install whichever package you need:

```bash
composer require rapira/http
composer require rapira/opentelemetry
composer require rapira/revolt
composer require --dev rapira/testing
```

Usage of each package is described in its own README: [`rapira/http`](packages/http/README.md),
[`rapira/opentelemetry`](packages/opentelemetry/README.md), [`rapira/revolt`](packages/revolt/README.md),
[`rapira/testing`](packages/testing/README.md).

## Contributing

Issues and pull requests for every package go to this repository; the package mirrors
([`rapira-rs/http-php`](https://github.com/rapira-rs/http-php), [`rapira-rs/opentelemetry-php`](https://github.com/rapira-rs/opentelemetry-php),
[`rapira-rs/testing-php`](https://github.com/rapira-rs/testing-php))
are read-only.
