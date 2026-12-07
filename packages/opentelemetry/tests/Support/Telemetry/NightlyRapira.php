<?php

declare(strict_types=1);

namespace Rapira\Sdk\Tests\Support\Telemetry;

use Internal\Path;
use Psr\Log\LoggerInterface;
use Rapira\Sdk\Testing\Common\DLoader;

/**
 * Provisions the `rapira` binary of the `nightly` release: span export through the host ships there first.
 *
 * {@see DLoader} resolves stable releases only, so the asset is fetched here and handed to it as a local archive
 * to extract with the layout of the host OS.
 */
final readonly class NightlyRapira
{
    private const TAG = 'nightly';

    /**
     * @param non-empty-string $phpVersion Embedded-PHP version of the asset, e.g. "8.5".
     */
    public function __construct(
        private Path $binary,
        private string $phpVersion,
        private LoggerInterface $logger,
    ) {}

    /**
     * Downloads the nightly build unless {@see $binary} exists; delete it to take a newer build.
     */
    public function ensure(): void
    {
        if ($this->binary->exists()) {
            return;
        }

        [$repository, $os, $arch] = self::target();
        $asset = $this->findAsset($repository, $os, $arch);

        $tempDir = Path::create(\sys_get_temp_dir())->join('rapira-nightly-' . \bin2hex(\random_bytes(6)));
        \mkdir((string) $tempDir, recursive: true);
        # The archive keeps its name: dload picks the extractor by the extension.
        $archive = $tempDir->join($asset['name']);

        try {
            $this->logger->debug("Downloading {$asset['name']} from {$repository}");
            \copy($asset['url'], (string) $archive, self::context('application/octet-stream'))
                or throw new \RuntimeException("cannot download {$asset['url']}");

            (new DLoader($this->logger, new \SplFileInfo((string) $archive)))
                ->download($this->binary->parent(), $this->phpVersion);
        } finally {
            @\unlink((string) $archive);
            @\rmdir((string) $tempDir);
        }

        $this->binary->exists() or throw new \RuntimeException("rapira binary not found at {$this->binary} after extraction");
    }

    /**
     * @return array{non-empty-string, non-empty-string, non-empty-string} Repository, OS and architecture as
     *         the asset names spell them.
     */
    private static function target(): array
    {
        $machine = \strtolower(\php_uname('m'));
        $arm = \in_array($machine, ['aarch64', 'arm64'], true);

        return match (\PHP_OS_FAMILY) {
            'Windows' => ['rapira-rs/rapira-windows', 'windows', $arm ? 'arm64' : 'x86_64'],
            'Darwin' => ['rapira-rs/rapira', 'macos', 'aarch64'],
            default => ['rapira-rs/rapira', 'linux', $arm ? 'aarch64' : 'x86_64'],
        };
    }

    /**
     * @return resource
     */
    private static function context(string $accept)
    {
        $headers = ['User-Agent: rapira-sdk-php-tests', "Accept: {$accept}"];
        $token = \getenv('GITHUB_TOKEN');
        if (\is_string($token) && $token !== '') {
            $headers[] = "Authorization: Bearer {$token}";
        }

        return \stream_context_create(['http' => ['header' => $headers, 'timeout' => 60, 'follow_location' => 1]]);
    }

    /**
     * @return array{name: non-empty-string, url: non-empty-string}
     */
    private function findAsset(string $repository, string $os, string $arch): array
    {
        $url = \sprintf('https://api.github.com/repos/%s/releases/tags/%s', $repository, self::TAG);
        $json = @\file_get_contents($url, context: self::context('application/vnd.github+json'));
        $json === false and throw new \RuntimeException("cannot read the {$repository} release " . self::TAG . ": {$url}");

        /** @var array{assets?: list<array{name: non-empty-string, url: non-empty-string}>} $release */
        $release = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        # Leaves out the `-static` Linux builds: they exist for some PHP versions only, the plain build for all.
        $pattern = \sprintf(
            '/^rapira-v.+-php%s-%s-%s\.(?:tar\.gz|zip)$/',
            \preg_quote($this->phpVersion, '/'),
            $os,
            $arch,
        );
        foreach ($release['assets'] ?? [] as $asset) {
            if (\preg_match($pattern, $asset['name']) === 1) {
                # The API URL of the asset, not `browser_download_url`: it takes the token of a rate-limited run.
                return ['name' => $asset['name'], 'url' => $asset['url']];
            }
        }

        throw new \RuntimeException("no asset of the {$repository} release " . self::TAG . " matches {$pattern}");
    }
}
