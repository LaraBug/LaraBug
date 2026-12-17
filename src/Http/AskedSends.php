<?php

declare(strict_types=1);

namespace LaraBug\Http;

use Throwable;
use LaraBug\Cve\InstalledPackages;
use LaraBug\Queue\QueueDepthReport;
use Psr\Http\Message\ResponseInterface;

/**
 * What the server asked this application to send, in its answer to any send.
 *
 * The server decides when it wants something the SDK used to send on a
 * schedule: the installed packages when it has not scanned them in a day
 * (X-LaraBug-Send-Packages), a queue depth sample at most once a minute per
 * project (X-LaraBug-Send-Queue-Depth). The application keeps nothing and
 * schedules nothing; the server keeps the clock.
 *
 * Never sent inside the send that was answered, which may be an exception
 * report a visitor is waiting on. It goes out after the request, between two
 * jobs, or when the process ends, whichever comes first.
 *
 * @internal
 */
final class AskedSends
{
    /** @var array<string, true> */
    private static array $pending = [];

    private static bool $shutdownRegistered = false;

    public static function noteAnswer(?ResponseInterface $response, Client $client): void
    {
        if ($response === null) {
            return;
        }

        if ($response->getHeaderLine('X-LaraBug-Send-Packages') === '1' && InstalledPackages::stillToSend()) {
            self::$pending['packages'] = true;
        }

        if ($response->getHeaderLine('X-LaraBug-Send-Queue-Depth') === '1') {
            self::$pending['queue_depth'] = true;
        }

        if (self::$pending === [] || self::$shutdownRegistered) {
            return;
        }

        self::$shutdownRegistered = true;

        // The client that was answered, rather than one resolved at shutdown,
        // when the container may already be gone.
        register_shutdown_function(static function () use ($client): void {
            self::sendPending($client);
        });
    }

    public static function hasPending(): bool
    {
        return self::$pending !== [];
    }

    /**
     * Send what was asked for. What these sends are answered with is sent too,
     * up to three rounds, so a question asked at shutdown is not left behind.
     */
    public static function sendPending(Client $client): void
    {
        for ($round = 0; $round < 3 && self::$pending !== []; $round++) {
            $pending = self::$pending;
            self::$pending = [];

            foreach (array_keys($pending) as $what) {
                try {
                    match ($what) {
                        'packages' => InstalledPackages::send($client),
                        'queue_depth' => QueueDepthReport::send($client),
                    };
                } catch (Throwable) {
                    // The server asks again.
                }
            }
        }
    }

    /**
     * @internal For tests, which run many applications in one process.
     */
    public static function reset(): void
    {
        self::$pending = [];
        self::$shutdownRegistered = false;
    }
}
