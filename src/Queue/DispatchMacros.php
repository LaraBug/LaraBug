<?php

declare(strict_types=1);

namespace LaraBug\Queue;

use Illuminate\Foundation\Bus\PendingChain;
use Illuminate\Foundation\Bus\PendingDispatch;

/**
 * Registers ->track() macros on PendingDispatch (which PendingClosureDispatch
 * inherits from) and PendingChain.
 *
 * @deprecated Has no effect: every job is tracked while `jobs.track_jobs` is on,
 *             and a job is left out with `jobs.ignore_jobs`. Kept so existing
 *             code keeps working; removed in 5.0.
 */
class DispatchMacros
{
    public static function register(): void
    {
        self::registerOnPendingDispatch();
        self::registerOnPendingChain();
    }

    protected static function registerOnPendingDispatch(): void
    {
        if (! method_exists(PendingDispatch::class, 'macro')) {
            return;
        }

        PendingDispatch::macro('track', function (bool $track = true) {
            $this->job->trackInLaraBug = $track;

            return $this;
        });
    }

    protected static function registerOnPendingChain(): void
    {
        if (! method_exists(PendingChain::class, 'macro')) {
            return;
        }

        PendingChain::macro('track', function (bool $track = true) {
            foreach ($this->chain as $job) {
                if (is_object($job)) {
                    $job->trackInLaraBug = $track;
                }
            }

            return $this;
        });
    }
}
