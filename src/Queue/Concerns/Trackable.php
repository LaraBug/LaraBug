<?php

declare(strict_types=1);

namespace LaraBug\Queue\Concerns;

/**
 * Meant to switch tracking on or off for one job.
 *
 * @deprecated Has no effect: every job is tracked while `jobs.track_jobs` is on,
 *             and a job is left out with `jobs.ignore_jobs`. Kept so existing
 *             code keeps working; removed in 5.0.
 */
trait Trackable
{
    public bool $trackInLaraBug = true;

    public function track(): self
    {
        $this->trackInLaraBug = true;

        return $this;
    }

    public function dontTrack(): self
    {
        $this->trackInLaraBug = false;

        return $this;
    }

    public function shouldTrackInLaraBug(): bool
    {
        return $this->trackInLaraBug ?? true;
    }
}
