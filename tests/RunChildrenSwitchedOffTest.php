<?php

namespace LaraBug\Tests;

use Illuminate\Support\Facades\DB;
use LaraBug\Console\CommandBuffer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use LaraBug\Console\ScheduledTaskBuffer;
use Illuminate\Console\Scheduling\Schedule;
use LaraBug\Console\ScheduledTaskListeners;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;

/**
 * A command and a scheduled task with LB_TRACK_RUN_QUERIES off before the
 * provider boots: reported as they always were, and nothing else.
 */
class RunChildrenSwitchedOffTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('larabug.commands.track_run_queries', false);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');

        // The package's own scheduled commands would each start a process.
        $app['config']->set('larabug.jobs.depth.enabled', false);
        $app['config']->set('larabug.retry_buffer.schedule', false);
        $app['config']->set('larabug.cve.enabled', false);

        $app->singleton(CommandBuffer::class, fn () => new class () extends CommandBuffer {
            /** @var array<int, array<string, mixed>> */
            public array $records = [];

            public function __construct()
            {
            }

            public function add(array $record): void
            {
                $this->records[] = $record;
            }
        });

        $app->singleton(ScheduledTaskBuffer::class, fn () => new class () extends ScheduledTaskBuffer {
            /** @var array<int, array<string, mixed>> */
            public array $records = [];

            public function __construct()
            {
            }

            public function add(array $record): void
            {
                $this->records[] = $record;
            }
        });
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Http::fake(['feeds.example.com/*' => Http::response('ok', 200)]);
    }

    protected function tearDown(): void
    {
        ScheduledTaskListeners::$inFlight = 0;

        parent::tearDown();
    }

    #[Test]
    public function a_command_is_reported_without_what_it_did()
    {
        Artisan::command('app:import', function () {
            DB::select('select 1 as one');
            Cache::get('import:42:progress');
            Http::get('https://feeds.example.com/products/42');
        });

        Artisan::call('app:import');

        $record = $this->app->make(CommandBuffer::class)->records[0];

        $this->assertSame('app:import', $record['command']);
        $this->assertSame(0, $record['exit_code']);
        $this->assertCarriesNoneOfTheFields($record);
    }

    #[Test]
    public function a_scheduled_task_is_reported_without_what_it_did()
    {
        $this->app->make(Schedule::class)->call(function () {
            DB::select('select 1 as carts');
            Cache::get('carts:count');
        })->name('Prune expired carts')->everyMinute();

        Artisan::call('schedule:run');

        $record = $this->app->make(ScheduledTaskBuffer::class)->records[0];

        $this->assertSame('Prune expired carts', $record['task']);
        $this->assertSame('ran', $record['status']);
        $this->assertCarriesNoneOfTheFields($record);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function assertCarriesNoneOfTheFields(array $record): void
    {
        foreach (['queries', 'cache', 'outgoing_requests', 'queries_dropped', 'cache_dropped', 'outgoing_requests_dropped'] as $field) {
            $this->assertArrayNotHasKey($field, $record);
        }
    }
}
