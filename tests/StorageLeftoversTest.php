<?php

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use LaraBug\Http\LocalFiles;
use GuzzleHttp\Psr7\Response;
use LaraBug\Http\Compression;
use LaraBug\Http\RetryBuffer;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Filesystem\Filesystem;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use LaraBug\Console\ScheduledTaskBuffer;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Scheduling\Schedule;
use LaraBug\Console\ScheduledTaskListeners;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class StorageLeftoversTest extends TestCase
{
    protected string $storage;

    protected string $buffer;

    public function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/larabug-storage-'.bin2hex(random_bytes(6));
        $this->buffer = "{$this->storage}/larabug/retry-buffer";

        mkdir($this->storage, 0775, true);

        $this->app->useStoragePath($this->storage);

        config([
            'larabug.environments' => ['testing'],
            'larabug.server' => 'https://larabug.test/api/log',
            'larabug.retry_buffer.path' => $this->buffer,
            'larabug.cve.enabled' => true,
            'larabug.cve.trigger' => 'both',
        ]);

        Compression::reset();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storage)) {
            exec('chmod -R u+w '.escapeshellarg($this->storage));
        }

        (new Filesystem())->deleteDirectory($this->storage);

        parent::tearDown();
    }

    #[Test]
    public function a_payload_is_kept_as_plain_json_and_nothing_compressed_is_ever_written()
    {
        $client = $this->client([
            new Response(200, ['Accept-Encoding' => 'gzip'], '{}'),
            new Response(503),
        ]);

        $client->reportRequests([['uri' => '/warm-up']]);
        $client->reportRequests(array_fill(0, 50, ['uri' => str_repeat('/orders', 20)]));

        $this->assertSame('gzip', $this->sent[1]['request']->getHeaderLine('Content-Encoding'));

        $kept = glob("{$this->buffer}/*.json");
        $this->assertCount(1, $kept);
        $this->assertSame('requests_batch', json_decode(file_get_contents($kept[0]), true)['type']);

        foreach ($this->filesUnderStorage() as $file) {
            $this->assertStringEndsNotWith('.gz', $file);
            $this->assertStringStartsNotWith("\x1f\x8b", (string) file_get_contents("{$this->storage}/{$file}"));
        }
    }

    #[Test]
    public function a_healthy_install_keeps_only_what_the_server_said_about_gzip()
    {
        $client = $this->client([
            new Response(200, ['Accept-Encoding' => 'gzip'], '{}'),
            new Response(201, ['Accept-Encoding' => 'gzip'], '{}'),
        ]);

        (new LaraBug($client))->handle(new Exception('Landed'));
        $client->reportRequests([['uri' => '/orders']]);

        $this->assertSame(['larabug/accepts-gzip'], $this->filesUnderStorage());
    }

    #[Test]
    public function a_refusal_leaves_nothing_on_disk()
    {
        $client = $this->client([new Response(401, [], '{}'), new Response(422, [], '{}')]);

        (new LaraBug($client))->handle(new Exception('Refused'));
        $client->reportRequests([['uri' => '/orders']]);

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function nothing_is_kept_without_a_login_key_however_long_the_server_cannot_be_reached()
    {
        $client = $this->client([$this->connectionFailure(), $this->connectionFailure()], login: '');

        $client->reportRequests([['uri' => '/orders']]);
        $client->reportCommands([['command' => 'inspire']]);

        $this->assertCount(2, $this->sent);
        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
        $this->assertFalse($client->keepsFailedSends());
    }

    #[Test]
    public function nothing_is_kept_without_a_project_key()
    {
        $stack = HandlerStack::create(new MockHandler([$this->connectionFailure()]));
        $client = new Client('login-key', '', new GuzzleClient(['handler' => $stack]));

        $client->reportRequests([['uri' => '/orders']]);

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function the_buffer_stays_within_its_bounds_while_the_server_stays_down()
    {
        config(['larabug.retry_buffer.max_events' => 5, 'larabug.retry_buffer.slow_answer' => 0]);

        $failures = array_map(fn () => new Response(503), range(1, 12));
        $client = $this->client($failures);

        foreach (range(1, 12) as $number) {
            $client->reportRequests([['number' => $number]]);
        }

        $this->assertCount(5, glob("{$this->buffer}/*.json"));
        $this->assertSame([], glob("{$this->buffer}/*.tmp"));
    }

    #[Test]
    public function a_temporary_file_of_a_writer_that_was_killed_goes_with_the_next_flush()
    {
        $this->entry(time() - 60);
        $abandoned = $this->entryName(time() - 7200, 'tmp');
        $writing = $this->entryName(time(), 'tmp');
        touch($abandoned, time() - 7200);
        touch($writing);

        RetryBuffer::fromConfig()->flush($this->client([new Response(200)]));

        $this->assertFileDoesNotExist($abandoned);
        $this->assertFileExists($writing);
    }

    #[Test]
    public function events_past_their_age_go_while_the_server_asks_to_wait()
    {
        config(['larabug.retry_buffer.max_age' => 3600]);

        $old = $this->entry(time() - 7200);
        $recent = $this->entry(time() - 60);
        file_put_contents("{$this->buffer}/.retry-after", (string) (time() + 300));

        $result = RetryBuffer::fromConfig()->flush($this->client([]));

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
        $this->assertSame(1, $result->remaining);
    }

    #[Test]
    public function files_in_the_buffers_directory_that_are_not_its_own_survive_writes_and_flushes()
    {
        config(['larabug.retry_buffer.max_events' => 1]);

        $theirs = $this->filesOfTheApplicationsOwn();

        $client = $this->client([new Response(503), new Response(503), new Response(200), new Response(200)]);

        (new LaraBug($client))->handle(new Exception('Kept'));
        (new LaraBug($client))->handle(new Exception('Kept and pushes the first out'));

        RetryBuffer::fromConfig()->flush($client);

        foreach ($theirs as $file) {
            $this->assertFileExists($file);
        }

        $this->assertCount(3, $this->sent);
    }

    #[Test]
    public function files_in_the_buffers_directory_that_are_not_its_own_survive_removing_everything()
    {
        $theirs = $this->filesOfTheApplicationsOwn();

        $this->entry(time() - 60);

        LocalFiles::prune(everything: true);

        foreach ($theirs as $file) {
            $this->assertFileExists($file);
        }

        $this->assertSame([], glob("{$this->buffer}/*-telemetry.json"));
    }

    #[Test]
    public function a_buffer_that_was_switched_off_is_removed_by_the_prune()
    {
        $this->entry(time() - 60);
        $this->entry(time() - 30);

        config(['larabug.retry_buffer.enabled' => false]);

        $this->artisan('larabug:flush')
            ->expectsOutput('[LaraBug] The retry buffer is disabled, nothing to send. `php artisan larabug:flush --prune` removes what it kept')
            ->assertExitCode(0);

        $this->assertCount(2, glob("{$this->buffer}/*.json"));

        $this->artisan('larabug:flush --prune')
            ->expectsOutput('[LaraBug] Removed 2 files')
            ->assertExitCode(0);

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function a_buffer_left_at_the_default_path_after_it_was_moved_is_removed()
    {
        $this->entry(time() - 60);
        touch("{$this->buffer}/.lock");

        $moved = "{$this->storage}/elsewhere";
        config(['larabug.retry_buffer.path' => $moved]);

        $removed = LocalFiles::prune();

        $this->assertCount(2, $removed);
        $this->assertDirectoryDoesNotExist($this->buffer);
    }

    #[Test]
    public function the_prune_leaves_a_buffer_in_use_alone_and_removes_what_it_no_longer_needs()
    {
        config(['larabug.retry_buffer.max_age' => 3600]);

        $old = $this->entry(time() - 7200);
        $recent = $this->entry(time() - 60);
        touch("{$this->buffer}/.lock");
        file_put_contents("{$this->buffer}/.retry-after", (string) (time() - 30));

        $removed = LocalFiles::prune();

        $this->assertSame([$old], array_keys($removed));
        $this->assertFileExists($recent);
        $this->assertFileExists("{$this->buffer}/.lock");
        $this->assertFileExists("{$this->buffer}/.retry-after", 'A pause that just ran out is how one process probes the server');
    }

    #[Test]
    public function the_lock_a_pause_and_the_directories_go_once_nothing_is_waiting()
    {
        mkdir($this->buffer, 0775, true);
        touch("{$this->buffer}/.lock");
        file_put_contents("{$this->buffer}/.retry-after", (string) (time() - 7200));

        LocalFiles::prune();

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function the_lock_stays_while_a_flush_holds_it()
    {
        mkdir($this->buffer, 0775, true);
        $lock = fopen("{$this->buffer}/.lock", 'c');
        flock($lock, LOCK_EX);

        try {
            LocalFiles::prune();

            $this->assertFileExists("{$this->buffer}/.lock");
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    #[Test]
    public function what_the_server_said_about_gzip_stays_while_it_is_still_true()
    {
        $this->remember('accepts-gzip', 'https://larabug.test/api/log');

        LocalFiles::prune();

        $this->assertFileExists("{$this->storage}/larabug/accepts-gzip");
    }

    #[Test]
    public function what_another_server_said_about_gzip_is_removed()
    {
        $this->remember('accepts-gzip', 'https://old-larabug.test/api/log');

        LocalFiles::prune();

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function what_the_server_said_about_gzip_is_removed_once_compression_is_switched_off()
    {
        $this->remember('accepts-gzip', 'https://larabug.test/api/log');
        config(['larabug.compression.enabled' => false]);

        LocalFiles::prune();

        $this->assertFileDoesNotExist("{$this->storage}/larabug/accepts-gzip");
    }

    #[Test]
    public function what_the_server_said_about_gzip_is_written_whole_or_not_at_all()
    {
        $client = $this->client([new Response(200, ['Accept-Encoding' => 'gzip'], '{}')]);

        $client->reportRequests([['uri' => '/orders']]);

        $this->assertSame('https://larabug.test/api/log', file_get_contents("{$this->storage}/larabug/accepts-gzip"));
        $this->assertSame(['larabug/accepts-gzip'], $this->filesUnderStorage());
    }

    #[Test]
    public function a_write_that_cannot_be_put_in_place_leaves_no_temporary_file()
    {
        mkdir("{$this->storage}/larabug/accepts-gzip/occupied", 0775, true);

        $this->assertFalse(LocalFiles::write("{$this->storage}/larabug/accepts-gzip", 'https://larabug.test/api/log'));

        $this->assertSame([], glob("{$this->storage}/larabug/*.tmp"));
    }

    #[Test]
    public function the_cve_mark_stays_while_it_holds()
    {
        $this->remember('cve-settled', (time() + 3600)."\ncomposer_lock:1:2:3");

        LocalFiles::prune();

        $this->assertFileExists("{$this->storage}/larabug/cve-settled");
    }

    #[Test]
    public function the_cve_mark_goes_once_it_has_run_out()
    {
        $this->remember('cve-settled', (time() - 60)."\ncomposer_lock:1:2:3");

        LocalFiles::prune();

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function the_cve_mark_goes_once_the_check_is_switched_off()
    {
        $this->remember('cve-settled', (time() + 3600)."\ncomposer_lock:1:2:3");
        config(['larabug.cve.trigger' => 'schedule']);

        LocalFiles::prune();

        $this->assertFileDoesNotExist("{$this->storage}/larabug/cve-settled");
    }

    #[Test]
    public function a_dry_run_lists_what_would_go_and_removes_nothing()
    {
        $this->entry(time() - 60);
        $this->remember('accepts-gzip', 'https://larabug.test/api/log');
        $this->remember('cve-settled', (time() + 3600)."\ncomposer_lock:1:2:3");

        $before = $this->filesUnderStorage();

        $this->artisan('larabug:flush --prune --all --dry-run')
            ->expectsOutputToContain('Would remove ')
            ->expectsOutput('[LaraBug] 3 files would be removed, nothing was removed')
            ->assertExitCode(0);

        $this->assertSame($before, $this->filesUnderStorage());
    }

    #[Test]
    public function all_removes_everything_the_package_keeps_on_disk()
    {
        $this->entry(time() - 60);
        touch("{$this->buffer}/.lock");
        file_put_contents("{$this->buffer}/.retry-after", (string) (time() + 300));
        touch($this->entryName(time(), 'tmp'));
        $this->remember('accepts-gzip', 'https://larabug.test/api/log');
        $this->remember('cve-settled', (time() + 3600)."\ncomposer_lock:1:2:3");

        $this->artisan('larabug:flush --all')
            ->expectsOutput('[LaraBug] Removed 6 files')
            ->assertExitCode(0);

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function an_upgrade_removes_what_earlier_versions_left()
    {
        config(['larabug.retry_buffer.max_age' => 3600]);

        $old = $this->entry(time() - 7200);
        touch("{$this->buffer}/.lock");
        file_put_contents("{$this->buffer}/.retry-after", (string) (time() - 86400));
        touch($abandoned = $this->entryName(time() - 7200, 'tmp'), time() - 7200);
        $this->remember('cve-settled', (time() - 86400)."\ncomposer_lock:1:2:3");

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($abandoned);
        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function other_commands_finishing_prune_nothing()
    {
        $old = $this->entry(time() - 86400 * 2);

        $this->app['events']->dispatch(new CommandFinished('migrate', new ArrayInput([]), new NullOutput(), 0));

        $this->assertFileExists($old);
    }

    #[Test]
    public function the_prune_is_scheduled_daily_on_every_server_while_there_is_something_to_prune()
    {
        config(['larabug.retry_buffer.enabled' => false]);

        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn ($event) => str_ends_with((string) $event->command, 'larabug:flush --prune')
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertFalse($events[0]->onOneServer);
        $this->assertFalse($events[0]->filtersPass($this->app));

        $this->remember('cve-settled', (time() - 60)."\ncomposer_lock:1:2:3");

        $this->assertTrue($events[0]->filtersPass($this->app));
    }

    #[Test]
    #[DefineEnvironment('withoutTheScheduledPrune')]
    public function the_prune_is_left_out_of_the_schedule_when_switched_off()
    {
        $commands = array_map(fn ($event) => (string) $event->command, $this->app->make(Schedule::class)->events());

        $this->assertSame([], array_filter($commands, fn (string $command) => str_ends_with($command, 'larabug:flush --prune')));
        $this->assertCount(1, array_filter($commands, fn (string $command) => str_ends_with($command, 'larabug:flush')));
    }

    #[Test]
    #[DefineEnvironment('withoutTheScheduledPrune')]
    public function an_upgrade_still_prunes_when_only_the_schedule_is_switched_off()
    {
        $old = $this->entry(time() - 86400 * 2);

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $this->assertFileDoesNotExist($old);
    }

    #[Test]
    #[DefineEnvironment('withoutThePruneOnUpgrade')]
    public function an_upgrade_prunes_nothing_when_switched_off()
    {
        $old = $this->entry(time() - 86400 * 2);

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $this->assertFileExists($old);
        $this->assertCount(1, array_filter(
            $this->app->make(Schedule::class)->events(),
            fn ($event) => str_ends_with((string) $event->command, 'larabug:flush --prune')
        ));
    }

    #[Test]
    #[DefineEnvironment('withoutThePruneOnUpgrade')]
    #[DefineEnvironment('withoutTheScheduledPrune')]
    public function the_command_still_prunes_with_both_switched_off()
    {
        $old = $this->entry(time() - 86400 * 2);

        $this->artisan('larabug:flush --prune')
            ->expectsOutput('[LaraBug] Removed 1 file')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($old);
    }

    #[Test]
    public function the_scheduled_prune_is_not_reported_as_a_scheduled_task()
    {
        $prune = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn ($event) => str_ends_with((string) $event->command, 'larabug:flush --prune')
        ))[0];

        $buffer = new class () extends ScheduledTaskBuffer {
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

        (new ScheduledTaskListeners($buffer))->onScheduledTaskSkipped((object) ['task' => $prune]);

        $this->assertSame([], $buffer->records);
    }

    #[Test]
    public function a_read_only_storage_never_reaches_the_application()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root writes to a read-only directory regardless of its mode.');
        }

        chmod($this->storage, 0555);

        $client = $this->client([
            new Response(200, ['Accept-Encoding' => 'gzip'], '{}'),
            $this->connectionFailure(),
            new Response(503, ['Retry-After' => '60']),
        ]);

        $client->reportRequests([['uri' => '/orders']]);
        $client->reportRequests([['uri' => '/orders']]);
        (new LaraBug($client))->handle(new Exception('Lost, as before'));

        $this->artisan('larabug:flush')->assertExitCode(0);
        $this->artisan('larabug:flush --prune --all')->expectsOutput('[LaraBug] Removed 0 files')->assertExitCode(0);

        $this->assertSame([], $this->filesUnderStorage());
    }

    #[Test]
    public function a_read_only_buffer_with_events_in_it_is_reported_as_not_removed()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root writes to a read-only directory regardless of its mode.');
        }

        $this->entry(time() - 60);
        chmod($this->buffer, 0555);

        $this->assertSame([], LocalFiles::prune(everything: true));
        $this->assertCount(1, glob("{$this->buffer}/*.json"));
    }

    #[Test]
    public function many_processes_writing_at_once_keep_the_buffer_within_its_bounds()
    {
        $processes = [];
        $script = $this->writerScript();

        foreach (range(1, 8) as $writer) {
            $processes[] = proc_open(
                [PHP_BINARY, $script, $this->buffer, '25', (string) $writer],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
        }

        foreach ($processes as $process) {
            $this->assertSame(0, proc_close($process));
        }

        $kept = glob("{$this->buffer}/*.json");

        $this->assertGreaterThanOrEqual(1, count($kept));
        $this->assertLessThanOrEqual(20, count($kept));
        $this->assertSame([], glob("{$this->buffer}/*.tmp"));

        foreach ($kept as $file) {
            $this->assertIsArray(json_decode((string) file_get_contents($file), true));
        }
    }

    #[Test]
    public function writers_and_a_prune_at_once_lose_no_directory_and_leave_no_temporary_files()
    {
        $script = $this->writerScript(pruneAlongside: true);

        $processes = [];

        foreach (range(1, 6) as $writer) {
            $processes[] = proc_open(
                [PHP_BINARY, $script, $this->buffer, '40', (string) $writer],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
        }

        foreach ($processes as $process) {
            $this->assertSame(0, proc_close($process));
        }

        $this->assertSame([], glob("{$this->buffer}/*.tmp"));
        $this->assertLessThanOrEqual(20, count(glob("{$this->buffer}/*.json")));
    }

    protected function withoutTheScheduledPrune($app): void
    {
        $app['config']->set('larabug.local_files.schedule_prune', false);
    }

    protected function withoutThePruneOnUpgrade($app): void
    {
        $app['config']->set('larabug.local_files.prune_on_upgrade', false);
    }

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $sent = [];

    /**
     * @param  array<int, mixed>  $answers
     */
    protected function client(array $answers, string $login = 'login-key'): Client
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return new Client($login, 'project-key', new GuzzleClient(['handler' => $stack]));
    }

    protected function connectionFailure(): ConnectException
    {
        return new ConnectException(
            'cURL error 7: Failed to connect to larabug.test',
            new Request('POST', 'https://larabug.test/api/log')
        );
    }

    /**
     * @return array<int, string>
     */
    protected function filesOfTheApplicationsOwn(): array
    {
        mkdir($this->buffer, 0775, true);

        $theirs = [
            "{$this->buffer}/config.json",
            "{$this->buffer}/1700000000.json",
            "{$this->buffer}/export.tmp",
            "{$this->buffer}/notes.txt",
        ];

        foreach ($theirs as $file) {
            file_put_contents($file, '{"theirs":true}');
            touch($file, time() - 86400 * 30);
        }

        return $theirs;
    }

    protected function entry(int $writtenAt): string
    {
        $path = $this->entryName($writtenAt, 'json');

        file_put_contents($path, json_encode(['type' => 'logs_batch', 'written_at' => $writtenAt]));

        return $path;
    }

    protected function entryName(int $writtenAt, string $extension): string
    {
        if (! is_dir($this->buffer)) {
            mkdir($this->buffer, 0775, true);
        }

        return sprintf('%s/%010d.000000-%s-telemetry.%s', $this->buffer, $writtenAt, bin2hex(random_bytes(4)), $extension);
    }

    protected function remember(string $name, string $contents): void
    {
        if (! is_dir("{$this->storage}/larabug")) {
            mkdir("{$this->storage}/larabug", 0775, true);
        }

        file_put_contents("{$this->storage}/larabug/{$name}", $contents);
    }

    /**
     * Every file under the test's storage, relative to it.
     *
     * @return array<int, string>
     */
    protected function filesUnderStorage(): array
    {
        if (! is_dir($this->storage)) {
            return [];
        }

        $files = array_map(
            fn ($file) => substr($file->getPathname(), strlen($this->storage) + 1),
            iterator_to_array(new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS)
            ), false)
        );

        sort($files);

        return $files;
    }

    /**
     * A process that keeps events in the buffer, bounded at 20, the way a web
     * worker does, and with $pruneAlongside one in three that also prunes it
     * the way the daily schedule does, directory removal included.
     */
    protected function writerScript(bool $pruneAlongside = false): string
    {
        $autoload = realpath(__DIR__.'/../vendor/autoload.php');
        $prune = $pruneAlongside ? 'true' : 'false';
        $script = "{$this->storage}/writer.php";

        file_put_contents($script, <<<PHP
            <?php
            require '{$autoload}';

            [, \$path, \$events, \$writer] = \$argv;

            \$buffer = new LaraBug\\Http\\RetryBuffer(\$path, maxEvents: 20, maxBytes: 1_000_000);

            for (\$number = 1; \$number <= (int) \$events; \$number++) {
                \$buffer->keep(['type' => 'logs_batch', 'writer' => (int) \$writer, 'number' => \$number]);

                if ({$prune} && (int) \$writer % 3 === 0) {
                    \$buffer->prune();
                }
            }
            PHP);

        return $script;
    }
}
