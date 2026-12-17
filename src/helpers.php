<?php

declare(strict_types=1);

use Illuminate\Foundation\Bus\PendingDispatch;

if (! function_exists('dispatch_tracked')) {
    /**
     * Dispatch a job. The same as dispatch().
     *
     * @deprecated Has no effect beyond dispatch(): every job is tracked while
     *             `jobs.track_jobs` is on. Removed in 5.0.
     */
    function dispatch_tracked(object $job): PendingDispatch
    {
        $job->trackInLaraBug = true;

        return dispatch($job);
    }
}
