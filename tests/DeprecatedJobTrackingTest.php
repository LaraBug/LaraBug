<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use LaraBug\Concerns\Trackable;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Contracts\Queue\ShouldQueue;
use LaraBug\Queue\Concerns\Trackable as QueueTrackable;

/**
 * The opt-in tracking API from before jobs were tracked by default. It no
 * longer changes anything, and code that still calls it must keep working
 * until it is removed.
 */
class DeprecatedJobTrackingTest extends TestCase
{
    #[Test]
    public function the_deprecated_tracking_calls_still_dispatch()
    {
        Bus::fake();

        dispatch(new DeprecatedTrackedJob())->track();
        dispatch_tracked(new DeprecatedTrackedJob());

        Bus::assertDispatchedTimes(DeprecatedTrackedJob::class, 2);
    }

    #[Test]
    public function the_deprecated_traits_still_answer()
    {
        $job = new DeprecatedTrackedJob();

        $this->assertTrue($job->shouldTrackInLaraBug());
        $this->assertFalse($job->dontTrack()->trackInLaraBug);
        $this->assertSame([], (new DeprecatedTaggedJob())->larabugTags());
    }
}

class DeprecatedTrackedJob implements ShouldQueue
{
    use QueueTrackable;

    public function handle(): void
    {
    }
}

class DeprecatedTaggedJob implements ShouldQueue
{
    use Trackable;

    public function handle(): void
    {
    }
}
