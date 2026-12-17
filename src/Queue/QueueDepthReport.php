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
 * sample a minute however many servers and workers the application runs, the
 * way the scheduled command on one server used to give. A queue whose workers
 * have stopped is still measured as long as anything else of the application
 * still reports, which is the case the depth is there for.
 *
 * @internal
 */
final class QueueDepthReport
{
    /**
     * Whether this application may be asked: depth sampling is on and this
     * environment reports.
     */
    public static function canSample(): bool
    {
        if (! config('larabug.jobs.depth.enabled', true)) {
            return false;
        }

        return in_array(config('app.env'), (array) config('larabug.environments'), true);
    }

    public static function send(Client $client): void
    {
        if (! self::canSample() || ! LimitBackoff::allows(LimitBackoff::TELEMETRY)) {
            return;
        }

        $samples = app(QueueDepthSampler::class)->sample();

        if ($samples === []) {
            return;
        }

        LimitBackoff::record($client->reportQueueDepth($samples), LimitBackoff::TELEMETRY);
    }
}
