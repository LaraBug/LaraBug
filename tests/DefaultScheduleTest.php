<?php

namespace LaraBug\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Console\Scheduling\ScheduleListCommand;

/**
 * Installing LaraBug adds nothing to the application's schedule. Only an
 * application that asks for the scheduled CVE scan gets it.
 */
class DefaultScheduleTest extends TestCase
{
    /** @var string|null Left as the config has it when null. */
    protected $trigger;

    protected function getEnvironmentSetUp($app)
    {
        if ($this->trigger !== null) {
            $app['config']->set('larabug.cve.trigger', $this->trigger);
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

        $this->assertStringNotContainsStringIgnoringCase('larabug', $this->scheduleList());
    }

    /** @test */
    public function the_schedule_and_both_triggers_bring_the_scan_back()
    {
        foreach (['schedule', 'both'] as $trigger) {
            $this->trigger = $trigger;
            $this->refreshApplication();

            $this->assertStringContainsString('larabug:scan', $this->scheduleList(), "trigger {$trigger}");
        }
    }

    protected function scheduleList(): string
    {
        Artisan::call('schedule:list');

        return Artisan::output();
    }
}
