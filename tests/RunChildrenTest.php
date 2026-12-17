<?php

namespace LaraBug\Tests;

use GuzzleHttp\Psr7\Request;
use LaraBug\Requests\Sampler;
use LaraBug\Mail\MailListeners;
use LaraBug\Console\RunChildren;
use LaraBug\Console\RunListeners;
use LaraBug\Console\CappedEntries;
use LaraBug\Console\CommandBuffer;
use LaraBug\Requests\RequestMonitor;
use GuzzleHttp\Psr7\Response as Psr7;
use LaraBug\Console\CommandListeners;
use LaraBug\Requests\RequestListeners;
use PHPUnit\Framework\Attributes\Test;
use LaraBug\Console\ScheduledTaskBuffer;
use LaraBug\Console\ScheduledTaskListeners;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response as ClientResponse;

/**
 * The queries, cache calls and outgoing calls of a command and of a scheduled
 * task, with the events handed to the listeners directly.
 */
class RunChildrenTest extends TestCase
{
    protected RunListeners $runs;

    protected CommandBuffer $commandBuffer;

    protected ScheduledTaskBuffer $taskBuffer;

    protected CommandListeners $commands;

    protected ScheduledTaskListeners $tasks;

    public function setUp(): void
    {
        parent::setUp();

        $this->listen();
    }

    protected function tearDown(): void
    {
        ScheduledTaskListeners::$inFlight = 0;

        parent::tearDown();
    }

    #[Test]
    public function a_commands_run_counts_its_offsets_from_the_moment_its_duration_starts()
    {
        $this->startCommand('app:import');

        $frame = \Closure::bind(fn () => end($this->stack), $this->commands, CommandListeners::class)();

        $this->assertSame($frame['start'], $this->startOf($frame['run']));
    }

    #[Test]
    public function a_tasks_run_counts_its_offsets_from_the_moment_its_duration_starts()
    {
        $task = $this->fakeTask('Prune expired carts');

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));

        [$startedAt, $run] = \Closure::bind(
            fn () => [$this->startedAt[spl_object_id($task)], $this->runs[spl_object_id($task)]],
            $this->tasks,
            ScheduledTaskListeners::class
        )();

        $this->assertSame($startedAt, $this->startOf($run));
    }

    #[Test]
    public function a_command_carries_the_queries_cache_calls_and_outgoing_calls_it_made()
    {
        $this->startCommand('app:import');

        $this->runs->onQueryExecuted($this->queryEvent('select * from users where id in (1, 2, 3)', 12.3456));
        $this->runs->onCacheMissed($this->cacheEvent('users:8213:profile', 'redis'));
        $this->runs->onCacheWritten($this->cacheEvent('users:8213:profile', 'redis', 600));
        $this->runs->onOutgoingRequest($this->outgoingEvent('POST', 'https://api.stripe.com/v1/customers/cus_4821?expand=subscriptions', 201));

        $record = $this->finishCommand('app:import');

        $this->assertSame('app:import', $record['command']);

        $this->assertCount(1, $record['queries']);
        $this->assertSame(['sql', 'hash', 'connection', 'duration_ms', 'start_ms'], array_keys($record['queries'][0]));
        $this->assertSame('select * from users where id in (...?)', $record['queries'][0]['sql']);
        $this->assertSame(md5('mysql,select * from users where id in (...?)'), $record['queries'][0]['hash']);
        $this->assertSame('mysql', $record['queries'][0]['connection']);
        $this->assertSame(12.346, $record['queries'][0]['duration_ms']);

        $this->assertCount(2, $record['cache']);
        $this->assertSame(['op', 'key_prefix', 'store', 'ttl', 'start_ms'], array_keys($record['cache'][0]));
        $this->assertSame(['miss', 'write'], array_column($record['cache'], 'op'));
        $this->assertSame('users:{int}:profile', $record['cache'][0]['key_prefix']);
        $this->assertSame('redis', $record['cache'][0]['store']);
        $this->assertSame([0, 600], array_column($record['cache'], 'ttl'));

        $this->assertCount(1, $record['outgoing_requests']);
        $this->assertSame(
            ['method', 'host', 'url', 'status_code', 'duration_ms', 'failed', 'error', 'start_ms'],
            array_keys($record['outgoing_requests'][0])
        );
        $this->assertSame('POST', $record['outgoing_requests'][0]['method']);
        $this->assertSame('api.stripe.com', $record['outgoing_requests'][0]['host']);
        $this->assertStringNotContainsString('cus_4821', $record['outgoing_requests'][0]['url']);
        $this->assertStringEndsWith('?expand=', $record['outgoing_requests'][0]['url']);
        $this->assertSame(201, $record['outgoing_requests'][0]['status_code']);
        $this->assertSame(0, $record['outgoing_requests'][0]['failed']);

        $this->assertSame(0, $record['queries_dropped']);
        $this->assertSame(0, $record['cache_dropped']);
        $this->assertSame(0, $record['outgoing_requests_dropped']);
    }

    #[Test]
    public function every_entry_is_the_one_a_request_records_for_the_same_event()
    {
        config(['larabug.requests.sample_rate' => 1.0]);

        $sampler = new Sampler();
        $sampler->decide(\Illuminate\Http\Request::create('/orders', 'GET'));

        $monitor = new RequestMonitor();
        $request = new RequestListeners($monitor, $sampler);

        $query = $this->queryEvent('insert into logs (a, b) values (1, 2), (3, 4)', 3.2);
        $hit = $this->cacheEvent('session:9f8c2a1b4d6e', 'redis');
        $write = $this->cacheEvent('report:2026-12-10', 'file', 3600);
        $call = $this->outgoingEvent('GET', 'https://api.example.com/orders/42?token=secret', 200);
        $refused = $this->outgoingEvent('GET', 'https://api.example.com/orders/42', null);

        $this->startCommand('app:import');

        foreach ([$request, $this->runs] as $listeners) {
            $listeners->onQueryExecuted($query);
            $listeners->onCacheHit($hit);
            $listeners->onCacheWritten($write);
            $listeners->onOutgoingRequest($call);
            $listeners->onOutgoingRequest($refused);
        }

        $onRun = $this->finishCommand('app:import');
        $onRequest = $monitor->toArray(\Illuminate\Http\Request::create('/orders', 'GET'), new \Illuminate\Http\Response('', 200), 1.0);

        $this->assertSame($this->withoutOffsets($onRequest['sql']), $this->withoutOffsets($onRun['queries']));
        $this->assertSame($this->withoutOffsets($onRequest['cache']), $this->withoutOffsets($onRun['cache']));
        $this->assertSame($this->withoutOffsets($onRequest['outgoing']), $this->withoutOffsets($onRun['outgoing_requests']));
    }

    #[Test]
    public function a_scheduled_task_carries_what_it_did()
    {
        $task = $this->fakeTask('Prune expired carts');

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('delete from carts where expires_at < ?', 40.0));
        $this->runs->onCacheForgotten($this->cacheEvent('carts:count', 'redis'));
        $this->runs->onOutgoingRequest($this->outgoingEvent('POST', 'https://hooks.example.com/pruned', 204));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($task));

        $record = $this->taskBuffer->records[0];

        $this->assertSame('Prune expired carts', $record['task']);
        $this->assertSame('ran', $record['status']);
        $this->assertSame(['delete from carts where expires_at < ?'], array_column($record['queries'], 'sql'));
        $this->assertSame(['forget'], array_column($record['cache'], 'op'));
        $this->assertSame([204], array_column($record['outgoing_requests'], 'status_code'));
        $this->assertSame(0, $record['queries_dropped']);
        $this->assertSame(0, $record['cache_dropped']);
        $this->assertSame(0, $record['outgoing_requests_dropped']);
    }

    #[Test]
    public function offsets_are_counted_from_the_start_of_the_run()
    {
        $this->startCommand('app:import');

        usleep(20000);

        $this->runs->onQueryExecuted($this->queryEvent('select 1', 5.0));
        $this->runs->onCacheHit($this->cacheEvent('settings', 'redis'));

        $record = $this->finishCommand('app:import');

        // Reported twenty milliseconds in, having taken five: it began around fifteen in.
        $this->assertGreaterThanOrEqual(14.0, $record['queries'][0]['start_ms']);
        $this->assertLessThan($record['duration_ms'], $record['queries'][0]['start_ms']);
        $this->assertGreaterThanOrEqual($record['queries'][0]['start_ms'], $record['cache'][0]['start_ms']);
    }

    #[Test]
    public function an_offset_never_lands_before_the_run_began()
    {
        $this->startCommand('app:import');

        $this->runs->onQueryExecuted($this->queryEvent('select 1', 60000.0));

        $this->assertSame(0.0, $this->finishCommand('app:import')['queries'][0]['start_ms']);
    }

    #[Test]
    public function a_run_that_stays_under_the_cap_keeps_every_query_in_order()
    {
        config(['larabug.requests.max_queries' => 5]);

        $this->startCommand('app:import');

        foreach ([3.0, 1.0, 2.0, 1.0, 9.0] as $duration) {
            $this->runs->onQueryExecuted($this->queryEvent('select * from orders where id = ?', $duration));
        }

        $record = $this->finishCommand('app:import');

        $this->assertSame([3.0, 1.0, 2.0, 1.0, 9.0], array_column($record['queries'], 'duration_ms'));
        $this->assertSame(0, $record['queries_dropped']);
    }

    #[Test]
    public function past_the_cap_the_slowest_queries_are_the_ones_kept()
    {
        config(['larabug.requests.max_queries' => 4]);

        $this->startCommand('app:import');

        foreach ([5.0, 1.0, 700.0, 2.0, 3.0, 900.0, 4.0, 800.0] as $index => $duration) {
            $this->runs->onQueryExecuted($this->queryEvent("select * from table_{$index}", $duration));
        }

        $record = $this->finishCommand('app:import');

        $this->assertSame([5.0, 700.0, 900.0, 800.0], array_column($record['queries'], 'duration_ms'));
        $this->assertSame(4, $record['queries_dropped']);
        $this->assertSame(8, count($record['queries']) + $record['queries_dropped']);
    }

    #[Test]
    public function a_statement_that_repeats_does_not_crowd_out_the_others()
    {
        config(['larabug.requests.max_queries' => 10]);

        $this->startCommand('app:import');

        $this->runs->onQueryExecuted($this->queryEvent('select * from orders', 40.0));

        for ($line = 1; $line <= 5000; $line++) {
            $this->runs->onQueryExecuted($this->queryEvent('select * from order_lines where order_id = ?', 0.2 + ($line % 7) / 10));
        }

        $this->runs->onQueryExecuted($this->queryEvent('update imports set finished_at = ?', 0.1));

        $record = $this->finishCommand('app:import');

        $statements = array_count_values(array_column($record['queries'], 'sql'));

        $this->assertSame(1, $statements['select * from orders']);
        $this->assertSame(1, $statements['update imports set finished_at = ?']);
        $this->assertSame(8, $statements['select * from order_lines where order_id = ?']);
        $this->assertSame(4992, $record['queries_dropped']);
        $this->assertSame(5002, count($record['queries']) + $record['queries_dropped']);
    }

    #[Test]
    public function repeats_make_room_for_statements_not_yet_seen_until_two_of_each_are_left()
    {
        config(['larabug.requests.max_queries' => 6]);

        $this->startCommand('app:import');

        foreach ([1.0, 2.0, 3.0, 4.0, 5.0, 6.0] as $duration) {
            $this->runs->onQueryExecuted($this->queryEvent('select * from order_lines where order_id = ?', $duration));
        }

        foreach (['a', 'b', 'c', 'd'] as $table) {
            $this->runs->onQueryExecuted($this->queryEvent("select * from {$table}", 0.1));
        }

        // Nothing is kept more than twice by now, so only a slower one gets in.
        $this->runs->onQueryExecuted($this->queryEvent('select * from e', 0.05));
        $this->runs->onQueryExecuted($this->queryEvent('select * from order_lines where order_id = ?', 5.5));
        $this->runs->onQueryExecuted($this->queryEvent('select * from f', 50.0));

        $record = $this->finishCommand('app:import');

        $this->assertSame(
            [
                'select * from order_lines where order_id = ?',
                'select * from a',
                'select * from b',
                'select * from c',
                'select * from order_lines where order_id = ?',
                'select * from f',
            ],
            array_column($record['queries'], 'sql')
        );
        $this->assertSame([6.0, 0.1, 0.1, 0.1, 5.5, 50.0], array_column($record['queries'], 'duration_ms'));
        $this->assertSame(7, $record['queries_dropped']);
    }

    #[Test]
    public function what_is_kept_past_the_cap_stays_in_the_order_it_ran()
    {
        config(['larabug.requests.max_queries' => 3]);

        $this->startCommand('app:import');

        foreach ([10.0, 30.0, 20.0, 50.0, 40.0] as $index => $duration) {
            $this->runs->onQueryExecuted($this->queryEvent("select * from table_{$index}", $duration));
            usleep(1000);
        }

        $record = $this->finishCommand('app:import');

        $offsets = array_column($record['queries'], 'start_ms');
        $sorted = $offsets;
        sort($sorted);

        $this->assertSame([30.0, 50.0, 40.0], array_column($record['queries'], 'duration_ms'));
        $this->assertSame($sorted, $offsets);
    }

    #[Test]
    public function cache_operations_past_the_cap_are_counted_without_being_kept()
    {
        config(['larabug.requests.max_cache_events' => 3]);

        $this->startCommand('app:import');

        foreach (range(1, 10) as $id) {
            $this->runs->onCacheHit($this->cacheEvent("users:{$id}:profile", 'redis'));
        }

        $this->runs->onCacheWritten($this->cacheEvent('import:progress', 'redis', 60));

        $record = $this->finishCommand('app:import');

        $this->assertSame(['hit', 'hit', 'hit'], array_column($record['cache'], 'op'));
        $this->assertSame(8, $record['cache_dropped']);
    }

    #[Test]
    public function past_the_cap_the_slowest_outgoing_calls_are_kept_and_a_failed_one_before_any()
    {
        config(['larabug.requests.max_outgoing' => 2]);

        $this->startCommand('app:sync');

        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/a', 200, 0.010));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/b', 200, 0.900));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/c', null));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/d', 200, 0.500));

        $record = $this->finishCommand('app:sync');

        $this->assertSame(
            ['https://api.example.com/b', 'https://api.example.com/c'],
            array_column($record['outgoing_requests'], 'url')
        );
        $this->assertSame([0, 1], array_column($record['outgoing_requests'], 'failed'));
        $this->assertSame(2, $record['outgoing_requests_dropped']);
    }

    #[Test]
    public function a_cap_of_zero_keeps_none_and_counts_every_one()
    {
        config([
            'larabug.requests.max_queries' => 0,
            'larabug.requests.max_cache_events' => 0,
            'larabug.requests.max_outgoing' => 0,
        ]);

        $this->startCommand('app:import');

        $this->runs->onQueryExecuted($this->queryEvent('select 1', 1.0));
        $this->runs->onQueryExecuted($this->queryEvent('select 2', 1.0));
        $this->runs->onCacheHit($this->cacheEvent('settings', 'redis'));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/a', 200));

        $record = $this->finishCommand('app:import');

        $this->assertSame([], $record['queries']);
        $this->assertSame([], $record['cache']);
        $this->assertSame([], $record['outgoing_requests']);
        $this->assertSame(2, $record['queries_dropped']);
        $this->assertSame(1, $record['cache_dropped']);
        $this->assertSame(1, $record['outgoing_requests_dropped']);
    }

    #[Test]
    public function what_a_run_holds_never_grows_past_its_caps()
    {
        config(['larabug.requests.max_queries' => 100]);

        $entries = new CappedEntries(100);

        mt_srand(7);

        for ($query = 0; $query < 20000; $query++) {
            $entries->add(['n' => $query], 'statement-'.mt_rand(0, 400), mt_rand(1, 100000) / 100);
        }

        mt_srand();

        $this->assertCount(100, $entries->all());
        $this->assertSame(19900, $entries->dropped());
    }

    #[Test]
    public function an_ignored_command_is_not_reported_and_nothing_it_does_is_recorded()
    {
        config(['larabug.commands.ignore' => ['app:housekeeping']]);

        $this->startCommand('app:housekeeping');
        $this->runs->onQueryExecuted($this->queryEvent('select 1', 1.0));
        $this->commands->onCommandFinished($this->commandEvent('app:housekeeping', 0));

        $this->assertCount(0, $this->commandBuffer->records);
    }

    #[Test]
    public function what_an_ignored_command_does_does_not_land_on_the_command_that_called_it()
    {
        config(['larabug.commands.ignore' => ['larabug:*']]);

        $this->startCommand('app:deploy');
        $this->runs->onQueryExecuted($this->queryEvent('select * from releases', 1.0));

        $this->startCommand('larabug:scan');
        $this->runs->onQueryExecuted($this->queryEvent('select * from cache_locks', 1.0));
        $this->commands->onCommandFinished($this->commandEvent('larabug:scan', 0));

        $this->runs->onQueryExecuted($this->queryEvent('update releases set live = ?', 1.0));

        $record = $this->finishCommand('app:deploy');

        $this->assertSame(
            ['select * from releases', 'update releases set live = ?'],
            array_column($record['queries'], 'sql')
        );
    }

    #[Test]
    #[DataProvider('commandsThatNeverEnd')]
    public function a_worker_scheduler_or_server_is_never_a_run_even_when_it_is_reported(string $command)
    {
        // A published config that predates the name, or took it out on purpose.
        config(['larabug.commands.ignore' => []]);

        $this->startCommand($command);
        $this->runs->onQueryExecuted($this->queryEvent('select * from jobs', 1.0));
        $this->runs->onCacheHit($this->cacheEvent('illuminate:queue:restart', 'redis'));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/a', 200));

        $record = $this->finishCommand($command);

        $this->assertSame($command, $record['command']);

        foreach (['queries', 'cache', 'outgoing_requests', 'queries_dropped', 'cache_dropped', 'outgoing_requests_dropped'] as $field) {
            $this->assertArrayNotHasKey($field, $record);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function commandsThatNeverEnd(): array
    {
        return [
            'queue:work' => ['queue:work'],
            'queue:listen' => ['queue:listen'],
            'horizon' => ['horizon'],
            'horizon:work' => ['horizon:work'],
            'horizon:supervisor' => ['horizon:supervisor'],
            'schedule:run' => ['schedule:run'],
            'schedule:work' => ['schedule:work'],
            'octane:start' => ['octane:start'],
            'octane:frankenphp' => ['octane:frankenphp'],
            'reverb:start' => ['reverb:start'],
            'pulse:check' => ['pulse:check'],
            'pulse:work' => ['pulse:work'],
        ];
    }

    #[Test]
    public function a_command_a_job_calls_inside_a_worker_is_a_run_and_the_worker_is_not()
    {
        $this->startCommand('queue:work');

        $this->runs->onQueryExecuted($this->queryEvent('select * from jobs where queue = ?', 1.0));

        $this->startCommand('app:rebuild-search-index');
        $this->runs->onQueryExecuted($this->queryEvent('select * from products', 30.0));
        $called = $this->finishCommand('app:rebuild-search-index');

        $this->runs->onQueryExecuted($this->queryEvent('delete from jobs where id = ?', 1.0));

        $this->assertSame(['select * from products'], array_column($called['queries'], 'sql'));
        $this->assertCount(1, $this->commandBuffer->records);
    }

    #[Test]
    public function what_a_task_does_belongs_to_the_task_and_not_to_the_scheduler()
    {
        $this->startCommand('schedule:run');

        $this->runs->onCacheMissed($this->cacheEvent('illuminate:schedule:interrupt', 'redis'));

        $first = $this->fakeTask('Prune expired carts');
        $this->tasks->onScheduledTaskStarting($this->taskEvent($first));
        $this->runs->onQueryExecuted($this->queryEvent('delete from carts where expires_at < ?', 1.0));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($first));

        $this->runs->onQueryExecuted($this->queryEvent('select * from cache_locks', 1.0));

        $second = $this->fakeTask('Send digest');
        $this->tasks->onScheduledTaskStarting($this->taskEvent($second));
        $this->runs->onQueryExecuted($this->queryEvent('select * from subscribers', 1.0));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($second));

        $this->commands->onCommandFinished($this->commandEvent('schedule:run', 0));

        $this->assertCount(0, $this->commandBuffer->records);
        $this->assertSame(['delete from carts where expires_at < ?'], array_column($this->taskBuffer->records[0]['queries'], 'sql'));
        $this->assertSame([], $this->taskBuffer->records[0]['cache']);
        $this->assertSame(['select * from subscribers'], array_column($this->taskBuffer->records[1]['queries'], 'sql'));
    }

    #[Test]
    public function a_command_a_task_runs_in_the_schedulers_process_leaves_its_queries_on_the_task()
    {
        $task = $this->fakeTask('app:prune-carts');

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));

        $this->startCommand('app:prune-carts');
        $this->runs->onQueryExecuted($this->queryEvent('delete from carts where expires_at < ?', 1.0));
        $this->commands->onCommandFinished($this->commandEvent('app:prune-carts', 0));

        $this->tasks->onScheduledTaskFinished($this->taskEvent($task));

        $this->assertCount(0, $this->commandBuffer->records);
        $this->assertSame(['delete from carts where expires_at < ?'], array_column($this->taskBuffer->records[0]['queries'], 'sql'));
    }

    #[Test]
    public function a_skipped_task_carries_none_of_the_fields()
    {
        $this->tasks->onScheduledTaskSkipped($this->taskEvent($this->fakeTask('Prune expired carts')));

        $this->assertArrayNotHasKey('queries', $this->taskBuffer->records[0]);
        $this->assertArrayNotHasKey('queries_dropped', $this->taskBuffer->records[0]);
    }

    #[Test]
    public function the_packages_own_task_records_nothing_and_leaves_nothing_behind()
    {
        $this->startCommand('app:outer');

        $flush = $this->fakeTask("'/usr/bin/php8.4' 'artisan' larabug:flush > '/dev/null' 2>&1");
        $this->tasks->onScheduledTaskStarting($this->taskEvent($flush));
        $this->runs->onCacheHit($this->cacheEvent('framework/schedule-9f8c2a1b4d6e', 'redis'));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($flush));

        $record = $this->finishCommand('app:outer');

        $this->assertCount(0, $this->taskBuffer->records);
        $this->assertSame([], $record['cache']);
    }

    #[Test]
    public function nothing_is_recorded_with_the_switch_off()
    {
        $this->listen(new RunListeners(false));

        $this->startCommand('app:import');
        $this->runs->onQueryExecuted($this->queryEvent('select 1', 1.0));
        $this->runs->onCacheHit($this->cacheEvent('settings', 'redis'));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://api.example.com/a', 200));
        $command = $this->finishCommand('app:import');

        $task = $this->fakeTask('Prune expired carts');
        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('select 1', 1.0));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($task));

        foreach ([$command, $this->taskBuffer->records[0]] as $record) {
            foreach (['queries', 'cache', 'outgoing_requests', 'queries_dropped', 'cache_dropped', 'outgoing_requests_dropped'] as $field) {
                $this->assertArrayNotHasKey($field, $record);
            }
        }

        $this->assertSame('app:import', $command['command']);
        $this->assertSame('ran', $this->taskBuffer->records[0]['status']);
    }

    #[Test]
    public function a_command_that_fails_still_carries_what_it_collected()
    {
        $this->startCommand('app:import');

        $this->runs->onQueryExecuted($this->queryEvent('select * from imports where id = ?', 2.0));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://feeds.example.com/products.csv', null));

        $record = $this->finishCommand('app:import', 1);

        $this->assertSame(1, $record['exit_code']);
        $this->assertSame(['select * from imports where id = ?'], array_column($record['queries'], 'sql'));
        $this->assertSame(1, $record['outgoing_requests'][0]['failed']);
        $this->assertSame('Connection failed', $record['outgoing_requests'][0]['error']);
    }

    #[Test]
    public function a_task_that_fails_still_carries_what_it_collected()
    {
        $task = $this->fakeTask('Send digest');

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('select * from subscribers', 2.0));
        $this->tasks->onScheduledTaskFailed($this->taskEvent($task));

        $this->assertSame('failed', $this->taskBuffer->records[0]['status']);
        $this->assertSame(['select * from subscribers'], array_column($this->taskBuffer->records[0]['queries'], 'sql'));
    }

    #[Test]
    public function two_runs_in_one_process_each_carry_only_their_own()
    {
        config(['larabug.requests.max_queries' => 2]);

        $this->startCommand('app:first');
        foreach ([1.0, 2.0, 3.0, 4.0] as $index => $duration) {
            $this->runs->onQueryExecuted($this->queryEvent("select * from first_{$index}", $duration));
        }
        $this->runs->onCacheHit($this->cacheEvent('first', 'redis'));
        $this->runs->onOutgoingRequest($this->outgoingEvent('GET', 'https://first.example.com', 200));
        $first = $this->finishCommand('app:first');

        // Between two runs there is nothing to record on.
        $this->runs->onQueryExecuted($this->queryEvent('select * from between_runs', 1.0));

        $this->startCommand('app:second');
        $this->runs->onQueryExecuted($this->queryEvent('select * from second', 1.0));
        $second = $this->finishCommand('app:second', 0, 1);

        $task = $this->fakeTask('Third');
        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($task));

        $this->assertSame(2, $first['queries_dropped']);

        $this->assertSame(['select * from second'], array_column($second['queries'], 'sql'));
        $this->assertSame(0, $second['queries_dropped']);
        $this->assertSame([], $second['cache']);
        $this->assertSame([], $second['outgoing_requests']);

        $this->assertSame([], $this->taskBuffer->records[0]['queries']);
        $this->assertSame(0, $this->taskBuffer->records[0]['queries_dropped']);
    }

    #[Test]
    public function a_command_called_by_another_keeps_its_own_and_hands_back_to_the_caller()
    {
        $this->startCommand('app:outer');
        $this->runs->onQueryExecuted($this->queryEvent('select * from outer_before', 1.0));

        $this->startCommand('app:inner');
        $this->runs->onQueryExecuted($this->queryEvent('select * from inner_only', 1.0));
        $inner = $this->finishCommand('app:inner');

        $this->runs->onQueryExecuted($this->queryEvent('select * from outer_after', 1.0));
        $outer = $this->finishCommand('app:outer', 0, 1);

        $this->assertSame(['select * from inner_only'], array_column($inner['queries'], 'sql'));
        $this->assertSame(['select * from outer_before', 'select * from outer_after'], array_column($outer['queries'], 'sql'));
    }

    #[Test]
    public function a_task_started_again_before_it_finished_does_not_leave_a_run_open()
    {
        $task = $this->fakeTask('Prune expired carts');

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('select * from lost', 1.0));

        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('select * from carts', 1.0));
        $this->tasks->onScheduledTaskFinished($this->taskEvent($task));

        $this->assertSame(['select * from carts'], array_column($this->taskBuffer->records[0]['queries'], 'sql'));
        $this->assertSame([], (fn () => $this->runs)->call($this->runs));
    }

    #[Test]
    public function once_every_run_has_ended_the_process_holds_none_of_them()
    {
        $this->startCommand('app:outer');
        $this->startCommand('queue:work');
        $this->startCommand('app:inner');

        $task = $this->fakeTask('Prune expired carts');
        $this->tasks->onScheduledTaskStarting($this->taskEvent($task));
        $this->runs->onQueryExecuted($this->queryEvent('select * from carts', 1.0));
        $this->tasks->onScheduledTaskFailed($this->taskEvent($task));

        $this->finishCommand('app:inner');
        $this->commands->onCommandFinished($this->commandEvent('queue:work', 0));
        $this->finishCommand('app:outer', 1);

        $this->runs->onQueryExecuted($this->queryEvent('select * from nowhere', 1.0));

        $this->assertSame([], (fn () => $this->runs)->call($this->runs));
        $this->assertNull((fn () => $this->recording)->call($this->runs));
    }

    #[Test]
    public function an_event_that_cannot_be_read_never_reaches_the_application()
    {
        $this->startCommand('app:import');

        $this->runs->onQueryExecuted(new \stdClass());
        $this->runs->onOutgoingRequest(new \stdClass());
        $this->runs->onQueryExecuted($this->queryEvent('select 1', 1.0));

        $this->assertSame(['select 1'], array_column($this->finishCommand('app:import')['queries'], 'sql'));
    }

    #[Test]
    public function a_run_that_does_not_record_hands_over_no_fields()
    {
        $this->assertSame([], (new RunChildren(false))->toArray());
    }

    private function listen(?RunListeners $runs = null): void
    {
        $this->runs = $runs ?? new RunListeners();

        // Skips the parent constructor, so no shutdown flush is registered and no client is needed.
        $this->commandBuffer = new class () extends CommandBuffer {
            /** @var array<int, array<string, mixed>> */
            public array $records = [];

            public function __construct()
            {
            }

            public function add(array $record): void
            {
                $this->records[] = $record;
            }
        };

        $this->taskBuffer = new class () extends ScheduledTaskBuffer {
            /** @var array<int, array<string, mixed>> */
            public array $records = [];

            public function __construct()
            {
            }

            public function add(array $record): void
            {
                $this->records[] = $record;
            }
        };

        $this->commands = new CommandListeners($this->commandBuffer, new MailListeners(), $this->runs);
        $this->tasks = new ScheduledTaskListeners($this->taskBuffer, $this->runs);
    }

    private function startCommand(string $command): void
    {
        $this->commands->onCommandStarting($this->commandEvent($command));
    }

    /** @return array<string, mixed> */
    private function finishCommand(string $command, int $exitCode = 0, ?int $position = null): array
    {
        $position ??= count($this->commandBuffer->records);

        $this->commands->onCommandFinished($this->commandEvent($command, $exitCode));

        $this->assertArrayHasKey($position, $this->commandBuffer->records, "{$command} was not recorded");

        return $this->commandBuffer->records[$position];
    }

    private function commandEvent(string $command, ?int $exitCode = null): object
    {
        $event = new \stdClass();
        $event->command = $command;
        $event->input = null;

        if ($exitCode !== null) {
            $event->exitCode = $exitCode;
        }

        return $event;
    }

    private function queryEvent(string $sql, float $time, string $connection = 'mysql'): object
    {
        $event = new \stdClass();
        $event->sql = $sql;
        $event->time = $time;
        $event->connectionName = $connection;

        return $event;
    }

    private function cacheEvent(string $key, string $store, ?int $seconds = null): object
    {
        $event = new \stdClass();
        $event->key = $key;
        $event->storeName = $store;

        if ($seconds !== null) {
            $event->seconds = $seconds;
        }

        return $event;
    }

    /**
     * A response received, or a connection that failed when the status is null.
     */
    private function outgoingEvent(string $method, string $url, ?int $status, ?float $transferTime = null): object
    {
        $event = new \stdClass();
        $event->request = new ClientRequest(new Request($method, $url));

        if ($status === null) {
            return $event;
        }

        $event->response = new ClientResponse(new Psr7($status));

        if ($transferTime !== null) {
            $event->response->transferStats = new \GuzzleHttp\TransferStats(new Request($method, $url), null, $transferTime);
        }

        return $event;
    }

    private function fakeTask(string $summary): object
    {
        return new class ($summary) {
            public string $expression = '* * * * *';

            public string $description;

            public ?string $command = null;

            public bool $withoutOverlapping = false;

            public function __construct(private string $summary)
            {
                $this->description = $summary;
            }

            public function getSummaryForDisplay(): string
            {
                return $this->summary;
            }
        };
    }

    private function startOf(RunChildren $run): float
    {
        return \Closure::bind(fn () => $this->start, $run, RunChildren::class)();
    }

    private function taskEvent(object $task): object
    {
        $event = new \stdClass();
        $event->task = $task;

        return $event;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function withoutOffsets(array $entries): array
    {
        return array_map(function (array $entry) {
            unset($entry['start_ms']);

            return $entry;
        }, $entries);
    }
}
