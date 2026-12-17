<?php

declare(strict_types=1);

namespace LaraBug\Concerns;

/**
 * Meant to opt a job into tracking while job monitoring was off by default.
 *
 * @deprecated Has no effect: every job is tracked while `jobs.track_jobs` is on,
 *             and a job is left out with `jobs.ignore_jobs`. Kept so existing
 *             code keeps working; removed in 5.0.
 */
trait Trackable
{
    public function shouldTrackInLaraBug(): bool
    {
        return true;
    }

    public function larabugTags(): array
    {
        return [];
    }

    public function larabugMetadata(): array
    {
        return [];
    }
}
