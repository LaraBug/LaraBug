<?php

declare(strict_types=1);

namespace LaraBug\Queue;

use LaraBug\Http\Client;
use LaraBug\Support\LimitBackoff;

/**
 * A queue depth sample, sent when the server asks for one.
 *
 * Every send of an application that may sample says so (X-LaraBug-Queue-Depth),
 * and the server asks at most once a minute per project, so there is one
 * sample a minute however many servers and workers the application runs,
 * without a scheduled task or a lock in the application's cache. A queue whose
 * workers have stopped is still measured as long as anything else of the
 * application reports, which is the case the depth is there for.
 *
 * @internal
 */
class QueueDepthReport
{
    protected static bool $skippedInThisProcess = false;

    /**
     * Whether this process may be asked: depth sampling is on and this
     * environment reports.
     */
    public static function canSample(): bool
    {
        if (static::$skippedInThisProcess) {
            return false;
        }

        if (! config('larabug.jobs.depth.enabled', true)) {
            return false;
        }

        return in_array(config('app.env'), (array) config('larabug.environments'), true);
    }

    /**
     * A process that has no business reaching the queues, such as a composer
     * install, whose build may have no broker to connect to.
     */
    public static function skipInThisProcess(): void
    {
        static::$skippedInThisProcess = true;
    }

    public static function send(Client $client): void
    {
        if (! static::canSample()) {
            return;
        }

        if (! LimitBackoff::allows(LimitBackoff::TELEMETRY)) {
            return;
        }

        $samples = app(QueueDepthSampler::class)->sample();

        if ($samples === []) {
            return;
        }

        LimitBackoff::record($client->reportQueueDepth($samples), LimitBackoff::TELEMETRY);
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(): void
    {
        static::$skippedInThisProcess = false;
    }
}
