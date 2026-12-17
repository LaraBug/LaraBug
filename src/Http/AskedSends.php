<?php

declare(strict_types=1);

namespace LaraBug\Http;

use Throwable;
use LaraBug\Cve\LockfileScan;
use LaraBug\Queue\QueueDepthReport;
use Psr\Http\Message\ResponseInterface;

/**
 * What the server asked this application to send, in its answer to any send.
 *
 * The server decides when it wants what the SDK used to send on a schedule:
 * the lockfiles it has had none of from the project for a day
 * (X-LaraBug-Lockfile-Wanted), and a queue depth sample at most once a minute
 * per project (X-LaraBug-Send-Queue-Depth). The application keeps nothing and
 * schedules nothing, the server keeps the clock.
 *
 * Never sent inside the send that was answered, which may be an exception
 * report a visitor is waiting on. It goes out after the request (Laravel's
 * terminating callbacks run once the response has gone), after a job in a
 * worker, or when the process ends, whichever comes first. The others find
 * nothing left.
 *
 * @internal
 */
class AskedSends
{
    /** @var array<string, true> */
    protected static array $pending = [];

    /** The client whose send was answered, rather than one resolved at shutdown, when the container may be gone. */
    protected static ?Client $client = null;

    protected static bool $shutdownRegistered = false;

    /**
     * Read what an answer asks for. Called for every answer, so it does as
     * little as it can.
     */
    public static function noteAnswer(ResponseInterface $response, Client $client): void
    {
        try {
            if (LockfileScan::noteWanted($response->getHeaderLine('X-LaraBug-Lockfile-Wanted'))) {
                static::$pending['lockfiles'] = true;
            }

            if ($response->getHeaderLine('X-LaraBug-Send-Queue-Depth') === '1' && QueueDepthReport::canSample()) {
                static::$pending['queue_depth'] = true;
            }

            if (static::$pending === []) {
                return;
            }

            static::$client = $client;

            if (static::$shutdownRegistered) {
                return;
            }

            static::$shutdownRegistered = true;

            register_shutdown_function(static fn () => static::sendPending());
        } catch (Throwable) {
            //
        }
    }

    public static function hasPending(): bool
    {
        return static::$pending !== [];
    }

    /**
     * Send what was asked for. What these sends are answered with is sent too,
     * up to three rounds, so a question asked at shutdown is not left behind.
     */
    public static function sendPending(): void
    {
        for ($round = 0; $round < 3 && static::$pending !== []; $round++) {
            $pending = static::$pending;
            $client = static::$client;

            static::$pending = [];

            if ($client === null) {
                return;
            }

            foreach (array_keys($pending) as $what) {
                try {
                    match ($what) {
                        'lockfiles' => LockfileScan::sendWanted($client),
                        'queue_depth' => QueueDepthReport::send($client),
                    };
                } catch (Throwable) {
                    // The server asks again.
                }
            }
        }
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(): void
    {
        static::$pending = [];
        static::$client = null;
        static::$shutdownRegistered = false;
    }
}
