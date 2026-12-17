<?php

namespace LaraBug\Tests;

use LaraBug\ServiceProvider;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class BootTest extends TestCase
{
    #[Test]
    public function booting_resolves_nothing_a_request_may_never_use()
    {
        $this->assertFalse($this->app->resolved(Schedule::class));
        $this->assertFalse($this->app->resolved('view'));
        $this->assertFalse($this->app->resolved('blade.compiler'));
    }

    #[Test]
    public function nothing_is_added_to_the_schedule_by_default()
    {
        $this->assertSame([], $this->scheduledCommands());

        Artisan::call('schedule:list');

        $this->assertStringNotContainsStringIgnoringCase('larabug', Artisan::output());
    }

    #[Test]
    #[DefineEnvironment('scanOnTheSchedule')]
    public function the_schedule_trigger_brings_the_scan_back()
    {
        $this->assertSame(['larabug:scan'], $this->scheduledCommands());

        Artisan::call('schedule:list');

        $this->assertStringContainsString('larabug:scan', Artisan::output());
    }

    #[Test]
    #[DefineEnvironment('aConfigPublishedBefore441')]
    public function a_config_published_before_4_4_1_adds_nothing_to_the_schedule()
    {
        $this->assertSame([], $this->scheduledCommands());

        Artisan::call('schedule:list');

        $this->assertStringNotContainsStringIgnoringCase('larabug', Artisan::output());
    }

    #[Test]
    #[DefineEnvironment('scheduledInAConfigPublishedBefore441')]
    public function the_queue_depth_is_never_scheduled_and_nothing_cleans_up_after_the_package()
    {
        $this->assertSame(['larabug:scan'], $this->scheduledCommands());
    }

    #[Test]
    #[DefineEnvironment('scheduledNextToTheRequestTrigger')]
    public function the_scheduled_setting_brings_the_scan_back_next_to_the_request_trigger()
    {
        $this->assertSame(['larabug:scan'], $this->scheduledCommands());
    }

    #[Test]
    #[DefineEnvironment('scheduledInAConfigPublishedBefore441')]
    public function the_scheduled_setting_brings_the_scan_back_with_the_old_both_trigger()
    {
        $this->assertSame(['larabug:scan'], $this->scheduledCommands());

        Artisan::call('schedule:list');

        $this->assertStringContainsString('larabug:scan', Artisan::output());
    }

    #[Test]
    #[DefineEnvironment('scanOnTheScheduleWithScanningOff')]
    public function nothing_is_scheduled_with_cve_scanning_off()
    {
        $this->assertSame([], $this->scheduledCommands());
    }

    protected function scanOnTheSchedule($app): void
    {
        $app['config']->set('larabug.cve.trigger', 'schedule');
    }

    /**
     * mergeConfigFrom() only merges the top level, so a published `cve` or
     * `jobs` section replaces the package's whole section: no `scheduled`.
     */
    protected function aConfigPublishedBefore441($app): void
    {
        $app['config']->set('larabug.cve', [
            'enabled' => true,
            'npm' => true,
            'trigger' => 'both',
            'schedule' => 'daily',
            'request_throttle_hours' => 24,
            'include_dev' => false,
            'lock_path' => null,
            'environment' => null,
        ]);

        $app['config']->set('larabug.jobs.track_jobs', true);
        $app['config']->set('larabug.jobs.depth', ['enabled' => true, 'queues' => null]);
        $app['config']->set('larabug.retry_buffer', ['enabled' => true, 'schedule' => true]);
    }

    protected function scheduledNextToTheRequestTrigger($app): void
    {
        $app['config']->set('larabug.cve.trigger', 'request');
        $app['config']->set('larabug.cve.scheduled', true);
    }

    protected function scheduledInAConfigPublishedBefore441($app): void
    {
        $this->aConfigPublishedBefore441($app);

        $app['config']->set('larabug.cve.scheduled', 'true');
    }

    protected function scanOnTheScheduleWithScanningOff($app): void
    {
        $app['config']->set('larabug.cve.enabled', false);
        $app['config']->set('larabug.cve.trigger', 'schedule');
        $app['config']->set('larabug.cve.scheduled', true);
    }

    /**
     * The package's commands on the schedule, by name.
     *
     * @return array<int, string>
     */
    protected function scheduledCommands(): array
    {
        $commands = array_map(
            fn (Event $event) => (string) $event->command,
            $this->app->make(Schedule::class)->events()
        );

        return array_values(array_map(
            fn (string $command) => (string) preg_replace('/^.*\s/', '', $command),
            array_filter($commands, fn (string $command) => str_contains($command, 'larabug'))
        ));
    }

    #[Test]
    public function the_blade_directive_is_there_once_blade_is_used()
    {
        $this->assertStringContainsString(
            'larabug::larabug-js-client',
            Blade::compileString('@larabugJavaScriptClient')
        );
    }

    #[Test]
    public function the_views_are_found_once_a_view_is_asked_for()
    {
        $this->assertTrue($this->app['view']->exists('larabug::larabug-js-client'));
    }

    #[Test]
    public function the_report_route_is_registered()
    {
        $this->assertCount(1, $this->reportRoutes());
    }

    #[Test]
    public function the_report_route_is_left_to_the_route_cache_when_there_is_one()
    {
        $provider = new class ($this->app) extends ServiceProvider {
            public function mapRoutes(): void
            {
                $this->mapLaraBugApiRoutes();
            }
        };

        $this->app['router']->setRoutes(new RouteCollection());

        $provider->mapRoutes();

        $this->assertCount(1, $this->reportRoutes());

        $this->app['router']->setRoutes(new RouteCollection());

        $cache = $this->app->getCachedRoutesPath();

        $this->assertFileDoesNotExist($cache);

        touch($cache);

        // Newer Laravel versions remember the answer for the life of the application.
        $this->app->instance('routes.cached', true);

        try {
            $this->assertTrue($this->app->routesAreCached());

            $provider->mapRoutes();

            $this->assertCount(0, $this->reportRoutes());
        } finally {
            unlink($cache);
        }
    }

    /**
     * @return array<int, Route>
     */
    protected function reportRoutes(): array
    {
        return array_values(array_filter(
            $this->app['router']->getRoutes()->getRoutes(),
            fn (Route $route) => $route->uri() === 'larabug-api/javascript-report'
        ));
    }
}
