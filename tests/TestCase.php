<?php

namespace LaraBug\Tests;

use Closure;
use LaraBug\LaraBug;
use LaraBug\Http\Client;
use LaraBug\ServiceProvider;
use LaraBug\Cve\LockfileScan;
use LaraBug\Http\Compression;
use LaraBug\Logger\LogBuffer;
use LaraBug\Support\LimitBackoff;
use LaraBug\Requests\TraceContext;
use LaraBug\Requests\QueryExplainer;
use Illuminate\Foundation\Application;
use LaraBug\Support\ExceptionGrouping;

class TestCase extends \Orchestra\Testbench\TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // The backoff is process wide on purpose, so a test that earns itself a
        // 402 would otherwise mute every test that runs after it.
        LimitBackoff::clear();

        // The pause after a server in trouble is process wide as well.
        Client::resetPause();

        // The trace is process wide too, so a parent one test continued would
        // otherwise be the parent of whatever the next test reports.
        TraceContext::reset();

        // A fingerprint callback is registered once per process, so one test
        // registering it would otherwise fingerprint every report after it.
        ExceptionGrouping::fingerprintUsing(null);

        // What a server said about gzip, the exceptions just reported and the
        // statements just explained are remembered for the process, so they
        // would otherwise carry from one test into the next.
        Compression::reset();
        LaraBug::forgetSleepingExceptions();
        QueryExplainer::forgetClaims();
        LockfileScan::reset();
    }

    protected function tearDown(): void
    {
        $this->discardBufferedLogLines();

        Client::resetPause();

        parent::tearDown();
    }

    /**
     * Drop the log lines a test left in the buffer without sending them.
     *
     * The package adds its channel to the default stack, so a test that
     * reports an exception leaves a line behind. Monolog closes the handler
     * when the garbage collector gets to it, which is during some later test,
     * and close() sends the line. That send cannot reach a server, and the
     * global config by then is the later test's, so the line landed in its
     * retry buffer and paused it. When that happened depended on the
     * collector, so the suite failed in some orders and on some PHP and
     * Laravel versions only.
     */
    protected function discardBufferedLogLines(): void
    {
        if (! $this->app?->resolved(LogBuffer::class)) {
            return;
        }

        Closure::bind(fn () => $this->buffer = [], $this->app[LogBuffer::class], LogBuffer::class)();
    }

    /**
     * @param Application $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }
}
