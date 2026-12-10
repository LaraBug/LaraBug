<?php

namespace LaraBug\Tests;

use RuntimeException;
use ReflectionProperty;
use LaraBug\Console\RunListeners;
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
 * A run's queries, cache calls and outgoing calls, end to end: the real
 * artisan, scheduler, database, cache and Http client, on the listeners the
 * provider itself subscribed, with only the records LaraBug would send
 * captured on the way out.
 */
class RunChildrenFromArtisanTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');

        // The package's own scheduled commands would each start a process.
        $app['config']->set('larabug.jobs.depth.enabled', false);
        $app['config']->set('larabug.retry_buffer.schedule', false);
        $app['config']->set('larabug.cve.enabled', false);

        // Bound over the provider's own, which was registered before this
        // runs and boots after it, so its listeners record into these.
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

        // Laravel only turns Symfony's console events into its own outside of
        // unit tests, and the command listener hears nothing else.
        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Http::fake(['feeds.example.com/*' => Http::response('ok', 200)]);
    }

    protected function tearDown(): void
    {
        ScheduledTaskListeners::$inFlight = 0;

        parent::tearDown();
    }

    #[Test]
    public function a_command_carries_what_it_did()
    {
        Artisan::command('app:import', function () {
            DB::select('select 1 as one');
            DB::select('select ? as two where ? in (1, 2, 3)', [2, 1]);

            Cache::put('import:42:progress', 10, 60);
            Cache::get('import:42:progress');
            Cache::get('import:42:missing');

            Http::get('https://feeds.example.com/products/42?token=secret');
        });

        Artisan::call('app:import');

        $record = $this->commandRecords()[0];

        $this->assertSame('app:import', $record['command']);
        $this->assertSame(0, $record['exit_code']);

        $this->assertSame(
            ['select 1 as one', 'select ? as two where ? in (...?)'],
            array_column($record['queries'], 'sql')
        );
        $this->assertSame(['testing', 'testing'], array_column($record['queries'], 'connection'));
        $this->assertSame(0, $record['queries_dropped']);

        $this->assertSame(['write', 'hit', 'miss'], array_column($record['cache'], 'op'));
        $this->assertSame('import:{int}:progress', $record['cache'][0]['key_prefix']);
        $this->assertSame(60, $record['cache'][0]['ttl']);
        $this->assertSame(0, $record['cache_dropped']);

        $this->assertCount(1, $record['outgoing_requests']);
        $this->assertSame('GET', $record['outgoing_requests'][0]['method']);
        $this->assertSame('feeds.example.com', $record['outgoing_requests'][0]['host']);
        $this->assertSame('https://feeds.example.com/products/{int}?token=', $record['outgoing_requests'][0]['url']);
        $this->assertSame(200, $record['outgoing_requests'][0]['status_code']);
        $this->assertSame(0, $record['outgoing_requests_dropped']);

        foreach (['queries', 'cache', 'outgoing_requests'] as $list) {
            foreach ($record[$list] as $entry) {
                $this->assertGreaterThanOrEqual(0.0, $entry['start_ms']);
                $this->assertLessThanOrEqual($record['duration_ms'], $entry['start_ms']);
            }
        }
    }

    #[Test]
    public function a_command_that_throws_still_carries_what_it_collected()
    {
        Artisan::command('app:import', function () {
            DB::select('select 1 as one');

            throw new RuntimeException('The feed was empty.');
        });

        try {
            Artisan::call('app:import');
        } catch (RuntimeException) {
        }

        $record = $this->commandRecords()[0];

        $this->assertNotSame(0, $record['exit_code']);
        $this->assertSame(['select 1 as one'], array_column($record['queries'], 'sql'));
    }

    #[Test]
    public function a_statement_that_was_only_pretended_is_not_recorded()
    {
        Artisan::command('app:import', function () {
            DB::pretend(fn () => DB::select('select 1 as pretended'));
            DB::select('select 2 as ran');
        });

        Artisan::call('app:import');

        $record = $this->commandRecords()[0];

        $this->assertSame(['select 2 as ran'], array_column($record['queries'], 'sql'));
        $this->assertSame(0, $record['queries_dropped']);
    }

    #[Test]
    public function a_command_past_the_cap_says_how_many_queries_it_left_out()
    {
        config(['larabug.requests.max_queries' => 5]);

        Artisan::command('app:import', function () {
            foreach (range(1, 40) as $id) {
                DB::select('select ? as id', [$id]);
            }
        });

        Artisan::call('app:import');

        $record = $this->commandRecords()[0];

        $this->assertCount(5, $record['queries']);
        $this->assertSame(35, $record['queries_dropped']);
    }

    #[Test]
    public function two_commands_in_one_process_each_carry_only_their_own()
    {
        Artisan::command('app:first', fn () => DB::select('select 1 as first'));
        Artisan::command('app:second', fn () => Cache::get('second'));

        Artisan::call('app:first');
        DB::select('select 0 as outside_any_run');
        Artisan::call('app:second');

        [$first, $second] = $this->commandRecords();

        $this->assertSame(['select 1 as first'], array_column($first['queries'], 'sql'));
        $this->assertSame([], $first['cache']);

        $this->assertSame([], $second['queries']);
        $this->assertSame(['miss'], array_column($second['cache'], 'op'));
    }

    #[Test]
    public function a_scheduled_task_carries_what_it_did_and_the_scheduler_carries_nothing()
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule->call(function () {
            DB::select('select 1 as carts');
            Cache::get('carts:count');
        })->name('Prune expired carts')->everyMinute();

        $schedule->call(function () {
            DB::select('select 2 as subscribers');
            Http::get('https://feeds.example.com/digest');
        })->name('Send digest')->everyMinute();

        Artisan::call('schedule:run');

        $this->assertSame([], $this->commandRecords());

        [$prune, $digest] = $this->taskRecords();

        $this->assertSame('Prune expired carts', $prune['task']);
        $this->assertSame('ran', $prune['status']);
        $this->assertSame(['select 1 as carts'], array_column($prune['queries'], 'sql'));
        $this->assertSame(['miss'], array_column($prune['cache'], 'op'));
        $this->assertSame([], $prune['outgoing_requests']);

        $this->assertSame('Send digest', $digest['task']);
        $this->assertSame(['select 2 as subscribers'], array_column($digest['queries'], 'sql'));
        $this->assertSame([], $digest['cache']);
        $this->assertSame(['https://feeds.example.com/digest'], array_column($digest['outgoing_requests'], 'url'));
    }

    #[Test]
    public function a_scheduled_task_that_throws_still_carries_what_it_collected()
    {
        $this->app->make(Schedule::class)->call(function () {
            DB::select('select 1 as subscribers');

            throw new RuntimeException('The mailer is down.');
        })->name('Send digest')->everyMinute();

        Artisan::call('schedule:run');

        $record = $this->taskRecords()[0];

        $this->assertSame('failed', $record['status']);
        $this->assertSame(['select 1 as subscribers'], array_column($record['queries'], 'sql'));
    }

    #[Test]
    public function a_command_called_from_a_scheduled_closure_leaves_its_queries_on_the_task()
    {
        Artisan::command('app:prune-carts', fn () => DB::select('select 1 as carts'));

        $this->app->make(Schedule::class)
            ->call(fn () => Artisan::call('app:prune-carts'))
            ->name('Prune expired carts')
            ->everyMinute();

        Artisan::call('schedule:run');

        $this->assertSame([], $this->commandRecords());
        $this->assertSame(['select 1 as carts'], array_column($this->taskRecords()[0]['queries'], 'sql'));
    }

    #[Test]
    public function it_only_records_in_a_console_process()
    {
        $runningInConsole = new ReflectionProperty($this->app, 'isRunningInConsole');
        $runningInConsole->setValue($this->app, false);

        try {
            $this->app->forgetInstance(RunListeners::class);

            $this->assertSame([], $this->app->make(RunListeners::class)->open()->toArray());
        } finally {
            $runningInConsole->setValue($this->app, null);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function commandRecords(): array
    {
        return $this->app->make(CommandBuffer::class)->records;
    }

    /** @return array<int, array<string, mixed>> */
    private function taskRecords(): array
    {
        return $this->app->make(ScheduledTaskBuffer::class)->records;
    }
}
