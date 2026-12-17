<?php

declare(strict_types=1);

namespace LaraBug\Queue;

use Closure;

/**
 * Mixin for Laravel's dispatch classes, providing IDE autocomplete for ->track().
 *
 * @mixin \Illuminate\Foundation\Bus\PendingDispatch
 * @mixin \Illuminate\Foundation\Bus\PendingChain
 * @mixin \Illuminate\Foundation\Bus\PendingClosureDispatch
 *
 * @deprecated Has no effect: every job is tracked while `jobs.track_jobs` is on,
 *             and a job is left out with `jobs.ignore_jobs`. Kept so existing
 *             code keeps working; removed in 5.0.
 */
class DispatchMixin
{
    /**
     * Enable LaraBug tracking for this specific job or chain.
     */
    public function track(): Closure
    {
        return function (bool $track = true) {
            $this->job->trackInLaraBug = $track;

            return $this;
        };
    }
}
