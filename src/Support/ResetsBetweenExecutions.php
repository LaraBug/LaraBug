<?php

declare(strict_types=1);

namespace LaraBug\Support;

use LaraBug\LaraBug;
use LaraBug\Requests\TraceContext;
use LaraBug\Requests\RequestMonitor;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;

/**
 * Forgets what one execution left behind before the next one starts, in a
 * process that runs many: an Octane worker serving request after request, a
 * queue worker running job after job.
 *
 * Without it the context one job set with LaraBug::context() and never needed
 * went out with the next job's exception, and under Octane a request's record
 * carried the queries and counters of every request the worker served before.
 *
 * @internal
 */
final class ResetsBetweenExecutions
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        // Named as strings: Octane is not a dependency, and listening for an
        // event nobody fires costs nothing.
        $events->listen([
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\TaskReceived',
            'Laravel\Octane\Events\TickReceived',
        ], $this->beforeOctaneExecution(...));

        $events->listen(JobProcessing::class, $this->beforeJob(...));
    }

    public function beforeOctaneExecution(): void
    {
        LaraBug::clearContext();

        TraceContext::reset();

        // The monitor is resolved once per worker, so the request starts here
        // rather than when the worker booted.
        if ($this->app->resolved(RequestMonitor::class)) {
            $this->app->make(RequestMonitor::class)->reset(microtime(true));
        }
    }

    /**
     * A job on the sync queue runs inside the execution that dispatched it,
     * and the context that execution set is still its own.
     */
    public function beforeJob(JobProcessing $event): void
    {
        if ($event->connectionName === 'sync') {
            return;
        }

        LaraBug::clearContext();
    }
}
