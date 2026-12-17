<?php

namespace LaraBug\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Console\Scheduling\ScheduleListCommand;

/**
 * Installing LaraBug adds nothing to the application's schedule. Only an
 * application that explicitly asks for the scheduled CVE scan gets it.
 */
class DefaultScheduleTest extends TestCase
{
    /** @var array Config set before the provider registers, by key. */
    protected $config = [];

    protected function getEnvironmentSetUp($app)
    {
        foreach ($this->config as $key => $value) {
            $app['config']->set($key, $value);
        }

        // Artisan builds the console kernel before the providers boot, and up
        // to Laravel 10 the kernel binds the schedule then.
        $app->make(\Illuminate\Contracts\Console\Kernel::class);
    }

    public function setUp(): void
    {
        if (! class_exists(ScheduleListCommand::class)) {
            $this->markTestSkipped('schedule:list arrived in Laravel 8.');
        }

        parent::setUp();
    }

    /** @test */
    public function the_default_config_adds_nothing_to_the_schedule()
    {
        $this->assertTrue((bool) config('larabug.cve.enabled'), 'CVE scanning is on by default');
        $this->assertSame('request', config('larabug.cve.trigger'));
        $this->assertFalse((bool) config('larabug.cve.scheduled'));

        $this->assertStringNotContainsStringIgnoringCase('larabug', $this->scheduleList());
    }

    /**
     * A config published before 3.9.1 replaces the whole cve section with
     * 'both', the old default, and has no 'scheduled' key.
     *
     * @test
     */
    public function a_published_config_with_both_adds_nothing_to_the_schedule()
    {
        $this->withConfig(['larabug.cve' => [
            'enabled' => true,
            'trigger' => 'both',
            'schedule' => 'daily',
            'request_throttle_hours' => 24,
            'include_dev' => false,
            'lock_path' => null,
            'environment' => null,
        ]]);

        $this->assertNull(config('larabug.cve.scheduled'));
        $this->assertStringNotContainsStringIgnoringCase('larabug', $this->scheduleList());
    }

    /** @test */
    public function the_schedule_trigger_adds_the_scan()
    {
        $this->withConfig(['larabug.cve.trigger' => 'schedule']);

        $this->assertStringContainsString('larabug:scan', $this->scheduleList());
    }

    /** @test */
    public function scheduled_adds_the_scan_alongside_the_request_and_both_triggers()
    {
        foreach (['request', 'both'] as $trigger) {
            $this->withConfig(['larabug.cve.trigger' => $trigger, 'larabug.cve.scheduled' => true]);

            $this->assertStringContainsString('larabug:scan', $this->scheduleList(), "trigger {$trigger}");
        }
    }

    /** @test */
    public function scheduled_set_from_the_environment_as_a_string_adds_the_scan()
    {
        $this->withConfig(['larabug.cve.scheduled' => 'true']);

        $this->assertStringContainsString('larabug:scan', $this->scheduleList());

        $this->withConfig(['larabug.cve.scheduled' => 'false']);

        $this->assertStringNotContainsStringIgnoringCase('larabug', $this->scheduleList());
    }

    protected function withConfig(array $config): void
    {
        $this->config = $config;
        $this->refreshApplication();
    }

    protected function scheduleList(): string
    {
        Artisan::call('schedule:list');

        return Artisan::output();
    }
}
