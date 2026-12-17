<?php

declare(strict_types=1);

namespace LaraBug\Cve;

use Throwable;
use LaraBug\Http\Client;
use Composer\InstalledVersions;
use Psr\Http\Message\ResponseInterface;

/**
 * The Composer packages this application runs, as Composer installed them, and
 * the vulnerability scan they feed without a schedule or a file of our own.
 *
 * Every send carries a fingerprint of the list (X-LaraBug-Packages). The server
 * answers X-LaraBug-Send-Packages when it has not scanned that list lately, and
 * the list then goes out once, after the work that is under way: when the
 * request terminates, on the worker's next loop, or when the process ends.
 * That is about once per deploy per server, and once a day after it, which is
 * how long the server trusts a scan.
 *
 * Read from Composer's own record of what it installed, so there is no
 * lockfile to read and parse, and the list is what was deployed: packages-dev
 * are not on a server installed with --no-dev, and are left out unless
 * `cve.include_dev` asks for them.
 *
 * @internal
 */
final class InstalledPackages
{
    /** @var array<string, string>|null */
    private static ?array $packages = null;

    private static ?string $fingerprint = null;

    private static bool $requested = false;

    private static bool $sent = false;

    /**
     * The fingerprint every send carries, null when there is nothing to scan
     * or scanning is off. Worked out once per process.
     */
    public static function fingerprint(): ?string
    {
        if (! config('larabug.cve.enabled', true)) {
            return null;
        }

        if (self::$fingerprint !== null) {
            return self::$fingerprint;
        }

        $packages = self::packages();

        if ($packages === []) {
            return null;
        }

        $lines = '';

        foreach ($packages as $name => $version) {
            $lines .= "{$name}@{$version}\n";
        }

        return self::$fingerprint = hash('sha256', $lines);
    }

    /**
     * Package name to version, sorted by name, the root package left out.
     *
     * @return array<string, string>
     */
    public static function packages(): array
    {
        if (self::$packages !== null) {
            return self::$packages;
        }

        if (! class_exists(InstalledVersions::class)) {
            return self::$packages = [];
        }

        $includeDev = (bool) config('larabug.cve.include_dev', false);
        $packages = [];

        try {
            foreach (InstalledVersions::getAllRawData() as $installed) {
                $root = $installed['root']['name'];

                foreach ($installed['versions'] as $name => $package) {
                    // Packages that are only provided or replaced have no
                    // version of their own, and the root is the application.
                    if ($name === $root || ! isset($package['pretty_version'])) {
                        continue;
                    }

                    if (! $includeDev && ! empty($package['dev_requirement'])) {
                        continue;
                    }

                    $packages[(string) $name] = (string) $package['pretty_version'];
                }
            }
        } catch (Throwable) {
            $packages = [];
        }

        ksort($packages);

        return self::$packages = $packages;
    }

    /**
     * Read the server's answer to any send. Asked for the list, it is sent
     * once, at the next of the moments listed above: the shutdown function is
     * the one that always comes, and the earlier ones send it sooner.
     */
    public static function noteAnswer(?ResponseInterface $response, Client $client): void
    {
        if ($response === null || self::$requested || self::$sent) {
            return;
        }

        if ($response->getHeaderLine('X-LaraBug-Send-Packages') !== '1') {
            return;
        }

        self::$requested = true;

        // The client that was asked, rather than one resolved at shutdown,
        // when the container may already be gone.
        register_shutdown_function(static function () use ($client): void {
            self::sendIfRequested($client);
        });
    }

    public static function requested(): bool
    {
        return self::$requested && ! self::$sent;
    }

    /**
     * Send the list, once per process, when the server asked for it.
     */
    public static function sendIfRequested(Client $client): void
    {
        if (! self::requested()) {
            return;
        }

        // Marked first: whatever the send does, it is not repeated.
        self::$sent = true;

        try {
            $payload = self::payload();

            if ($payload !== null) {
                $client->report($payload);
            }
        } catch (Throwable) {
            // The server asks again when it still has not got the list.
        }
    }

    /**
     * The scan, in the shape `larabug:scan` sends a composer.lock in.
     *
     * @return array<string, mixed>|null
     */
    public static function payload(): ?array
    {
        $fingerprint = self::fingerprint();

        if ($fingerprint === null) {
            return null;
        }

        $packages = self::packages();

        return [
            'type' => 'cve_scan',
            'composer_lock' => [
                'content_hash' => $fingerprint,
                'packages' => $packages,
                'php_version' => PHP_VERSION,
                'framework' => isset($packages['laravel/framework']) ? 'laravel' : null,
                'framework_version' => $packages['laravel/framework'] ?? null,
                'environment' => config('larabug.cve.environment') ?: config('app.env'),
                'source' => 'installed',
            ],
        ];
    }

    /**
     * @internal For tests, which run many applications in one process.
     */
    public static function reset(): void
    {
        self::$packages = null;
        self::$fingerprint = null;
        self::$requested = false;
        self::$sent = false;
    }
}
