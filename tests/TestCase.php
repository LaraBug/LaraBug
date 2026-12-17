<?php

namespace LaraBug\Tests;

use Closure;
use LaraBug\LaraBug;
use LaraBug\Http\Client;
use LaraBug\Http\AskedSends;
use LaraBug\ServiceProvider;
use LaraBug\Cve\LockfileScan;
use LaraBug\Http\Compression;
use LaraBug\Logger\LogBuffer;
use LaraBug\Support\Leftovers;
use LaraBug\Support\LimitBackoff;
use LaraBug\Requests\TraceContext;
use LaraBug\Queue\QueueDepthReport;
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

        // The same for the report filter.
        LaraBug::filterReportsUsing(null);

        // What a server said about gzip, the exceptions just reported and the
        // statements just explained are remembered for the process, so they
        // would otherwise carry from one test into the next.
        Compression::reset();
        LaraBug::forgetSleepingExceptions();
        QueryExplainer::forgetClaims();
        LockfileScan::reset();
        Leftovers::forgetTheLook();
        AskedSends::reset();
        QueueDepthReport::reset();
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
    /**
     * Keys to send with, set before the provider registers: without them the
     * package collects nothing and sends nothing.
     */
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('larabug.login_key', 'login-key');
        $app['config']->set('larabug.project_key', 'project-key');
    }

    /**
     * The listeners this package registered for an event, told apart from the
     * framework's own by the class they belong to.
     *
     * @return array<int, string>
     */
    protected function ourListeners(string $event): array
    {
        $ours = [];

        foreach ($this->app['events']->getRawListeners()[$event] ?? [] as $listener) {
            $owner = match (true) {
                is_string($listener) => $listener,
                is_array($listener) => is_object($listener[0]) ? $listener[0]::class : (string) $listener[0],
                $listener instanceof Closure => ($this->closureOwner($listener)),
                default => '',
            };

            if (str_starts_with($owner, 'LaraBug\\')) {
                $ours[] = $owner;
            }
        }

        return $ours;
    }

    private function closureOwner(Closure $closure): string
    {
        $reflection = new \ReflectionFunction($closure);

        $owner = $reflection->getClosureThis() ?? $reflection->getClosureScopeClass()?->getName();

        return is_object($owner) ? $owner::class : (string) $owner;
    }

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }
}
