<?php

namespace LaraBug\Tests;

use Mockery;
use Exception;
use Carbon\Carbon;
use LaraBug\LaraBug;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use LaraBug\Queue\JobMonitor;
use LaraBug\Tests\Mocks\CveClient;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Contracts\Queue\Job;
use LaraBug\Tests\Mocks\LaraBugClient;
use LaraBug\Tests\Mocks\SpyCacheStore;
use Illuminate\Console\Scheduling\Event;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Scheduling\Schedule;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * LaraBug stores nothing in the application: no files and no cache entries.
 * The default cache is a spy that records and refuses every write, and the
 * file cache and storage directories are compared before and after.
 */
class NothingStoredTest extends TestCase
{
    /** @var string */
    protected $fileCache;

    /** @var array */
    protected $storageBefore;

    protected function getEnvironmentSetUp($app)
    {
        $this->fileCache = sys_get_temp_dir().'/larabug-nothing-stored-'.uniqid();

        $app['config']->set('cache.stores.spy', ['driver' => 'spy']);
        $app['config']->set('cache.stores.file', ['driver' => 'file', 'path' => $this->fileCache]);
        $app['config']->set('cache.default', 'spy');
        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.sleep', 60);
        $app['config']->set('larabug.cve.enabled', true);
        // Both and scheduled, so the scheduled scan is there to check as well.
        $app['config']->set('larabug.cve.trigger', 'both');
        $app['config']->set('larabug.cve.scheduled', true);

        // Reset before the application boots, so a write while booting counts.
        SpyCacheStore::$writes = [];
        SpyCacheStore::$throw = true;

        // Registered before anything resolves the default store, which some
        // Laravel versions do while booting.
        $app['cache']->extend('spy', function () {
            return $this->repository(new SpyCacheStore());
        });

        // Artisan builds the console kernel before the providers boot, and up
        // to Laravel 10 the kernel binds the schedule then. Testbench builds it
        // later, which would leave the scan on a schedule nothing reads.
        $app->make(\Illuminate\Contracts\Console\Kernel::class);
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->storageBefore = $this->filesIn(storage_path());
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @test */
    public function reporting_an_exception_stores_nothing()
    {
        $larabug = new LaraBug($client = new LaraBugClient('login', 'project'));

        $exception = new Exception('Order 1 not found');

        $this->assertSame(LaraBugClient::RESPONSE_ID, $larabug->handle($exception)->id);
        $this->assertFalse($larabug->handle($exception), 'a repeat within the sleep is not sent');

        $client->assertRequestsSent(1);

        $this->assertNothingStored();
    }

    /** @test */
    public function a_refused_failed_or_timed_out_report_stores_nothing()
    {
        $client = new \LaraBug\Http\Client('', '');
        $client->setGuzzleHttpClient(new Client([
            'handler' => MockHandler::createWithMiddleware([
                new Response(401, [], '{}'),
                new Response(500, [], '{}'),
                new ConnectException('timed out', new GuzzleRequest('POST', 'https://www.larabug.com/api/log')),
                new Exception('boom'),
            ]),
        ]));

        $larabug = new LaraBug($client);

        for ($i = 1; $i <= 4; $i++) {
            $larabug->handle(new Exception("Order {$i} not found"));
        }

        $this->assertNothingStored();
    }

    /** @test */
    public function a_javascript_report_stores_nothing()
    {
        $this->app->instance('larabug', new LaraBug(new LaraBugClient('login', 'project')));

        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('larabug-api/javascript-report', ['message' => 'x is undefined', 'url' => 'https://example.com'])
            ->assertStatus(200);

        $this->assertNothingStored();
    }

    /**
     * The one exception: the route's throttle middleware is Laravel's rate
     * limiter, which keeps its count per client in the application's cache.
     *
     * @test
     */
    public function the_javascript_reports_rate_limit_is_the_only_cache_entry()
    {
        SpyCacheStore::$throw = false;

        $this->app->instance('larabug', new LaraBug(new LaraBugClient('login', 'project')));

        $this->postJson('larabug-api/javascript-report', ['message' => 'x is undefined'])->assertStatus(200);

        $this->assertNotEmpty(SpyCacheStore::$writes);

        foreach (SpyCacheStore::$writes as $write) {
            $this->assertMatchesPattern('/^\w+ [0-9a-f]{40}(:timer)?$/', $write);
        }
    }

    /** @test */
    public function tracking_queued_jobs_stores_nothing()
    {
        $monitor = new JobMonitor($client = new LaraBugClient('login', 'project'), $this->app['config']->get('larabug'));

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('getRawBody')->andReturn(json_encode(['uuid' => 'job-1', 'displayName' => 'App\\Jobs\\SendInvoice']));
        $job->shouldReceive('getJobId')->andReturn('1');
        $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendInvoice');
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('attempts')->andReturn(1);

        $monitor->trackJobStarted($job, 'sync');
        $monitor->trackJobCompleted($job, 'sync', 12.5, 1024);
        $monitor->trackJobFailed($job, 'sync', new Exception('Invoice failed'), 3.0);
        $monitor->flush();

        $this->assertNotEmpty($client->getRequests());
        $this->assertNothingStored();
    }

    /** @test */
    public function the_test_command_stores_nothing()
    {
        $this->app->instance('larabug', new LaraBug(new LaraBugClient('login', 'project')));

        $this->artisan('larabug:test')->assertExitCode(0);

        $this->assertNothingStored();
    }

    /** @test */
    public function a_cve_scan_stores_nothing()
    {
        $lock = $this->fileCache.'-composer.lock';
        file_put_contents($lock, json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']]]));

        $this->app->instance(\LaraBug\Http\Client::class, $client = new CveClient());

        $this->artisan('larabug:scan', ['--lock' => $lock])->assertExitCode(0);

        unlink($lock);

        $client->assertRequestsSent(1);
        $this->assertNothingStored();
    }

    /** @test */
    public function sending_the_lockfile_after_a_composer_install_stores_nothing()
    {
        $history = [];
        $this->app->instance(\LaraBug\Http\Client::class, $this->recordingClient($history, [new Response(202)]));

        $this->withLockfile(function () {
            event(new \Illuminate\Console\Events\CommandFinished(
                'package:discover',
                new \Symfony\Component\Console\Input\ArrayInput([]),
                new \Symfony\Component\Console\Output\NullOutput(),
                0
            ));
        });

        $this->assertCount(1, $history);
        $this->assertNothingStored();
    }

    /** @test */
    public function sending_the_lockfile_larabug_asked_for_stores_nothing()
    {
        $history = [];
        $client = $this->recordingClient($history, [
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{"id":"1"}'),
            new Response(202),
        ]);

        $this->withLockfile(function () use ($client) {
            (new LaraBug($client))->handle(new Exception('Order 1 not found'));
        });

        $this->assertCount(2, $history);
        $this->assertNothingStored();
    }

    /**
     * withoutOverlapping() and onOneServer() both keep a mutex in the
     * application's cache.
     *
     * @test
     */
    public function the_scheduled_cve_scan_takes_no_cache_mutex()
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), function (Event $event) {
            return strpos((string) $event->command, 'larabug:scan') !== false;
        }));

        $this->assertCount(1, $events);
        $this->assertFalse($events[0]->withoutOverlapping);
        $this->assertFalse($events[0]->onOneServer);
    }

    /** @test */
    public function no_request_or_command_runs_anything_of_larabugs_when_it_ends()
    {
        \Illuminate\Support\Facades\Route::get('larabug-plain', function () {
            return 'ok';
        });

        $this->get('larabug-plain')->assertStatus(200);
        $this->app->terminate();

        $this->assertNothingStored();
    }

    /** @test */
    public function a_repeat_is_not_sent_within_the_sleep_and_is_after_it()
    {
        Carbon::setTestNow('2026-01-01 00:00:00');

        $larabug = new LaraBug($client = new LaraBugClient('login', 'project'));
        $exception = new Exception('Order 1 not found');

        $larabug->handle($exception);
        Carbon::setTestNow('2026-01-01 00:00:59');
        $larabug->handle($exception);

        $client->assertRequestsSent(1);

        Carbon::setTestNow('2026-01-01 00:01:00');
        $larabug->handle($exception);

        $client->assertRequestsSent(2);
    }

    /**
     * A long running process (Octane, a queue worker) builds LaraBug again for
     * every request or job, and still remembers what it sent.
     *
     * @test
     */
    public function the_sleep_lasts_for_the_life_of_the_process()
    {
        $exception = new Exception('Order 1 not found');

        (new LaraBug($first = new LaraBugClient('login', 'project')))->handle($exception);
        (new LaraBug($second = new LaraBugClient('login', 'project')))->handle($exception);

        $first->assertRequestsSent(1);
        $second->assertRequestsSent(0);
    }

    /** @test */
    public function the_sleep_is_capped_so_a_long_running_worker_cannot_grow_it_without_end()
    {
        $larabug = new LaraBug(new LaraBugClient('login', 'project'));

        $data = function (int $i) {
            return ['host' => 'localhost', 'method' => 'GET', 'exception' => "Order {$i} not found", 'line' => 1, 'file' => 'a.php', 'class' => 'Exception'];
        };

        for ($i = 1; $i <= 1500; $i++) {
            $larabug->addExceptionToSleep($data($i));
        }

        $this->assertCount(1000, $this->sleeping());
        $this->assertFalse($larabug->isSleepingException($data(500)), 'the oldest go first');
        $this->assertTrue($larabug->isSleepingException($data(501)));
        $this->assertTrue($larabug->isSleepingException($data(1500)));
    }

    /** @test */
    public function expired_sleeps_are_dropped_from_memory()
    {
        Carbon::setTestNow('2026-01-01 00:00:00');

        $larabug = new LaraBug(new LaraBugClient('login', 'project'));

        for ($i = 1; $i <= 5; $i++) {
            $larabug->handle(new Exception("Order {$i} not found"));
        }

        $this->assertCount(5, $this->sleeping());

        Carbon::setTestNow('2026-01-01 00:01:00');

        $larabug->handle(new Exception('Order 99 not found'));

        $this->assertCount(1, $this->sleeping());
    }

    /** @test */
    public function nothing_is_remembered_when_sleep_is_zero()
    {
        $this->app['config']['larabug.sleep'] = 0;

        $larabug = new LaraBug($client = new LaraBugClient('login', 'project'));
        $exception = new Exception('Order 1 not found');

        $larabug->handle($exception);
        $larabug->handle($exception);

        $client->assertRequestsSent(2);
        $this->assertSame([], $this->sleeping());
    }

    protected function recordingClient(array &$history, array $responses): \LaraBug\Http\Client
    {
        $stack = \GuzzleHttp\HandlerStack::create(new MockHandler($responses));
        $stack->push(\GuzzleHttp\Middleware::history($history));

        $client = new \LaraBug\Http\Client('login', 'project');
        $client->setGuzzleHttpClient(new Client(['handler' => $stack]));

        return $client;
    }

    protected function withLockfile(callable $callback): void
    {
        $lock = $this->fileCache.'-composer.lock';
        file_put_contents($lock, json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']]]));

        $this->app['config']['larabug.cve.lock_path'] = $lock;

        try {
            $callback();
        } finally {
            unlink($lock);
        }
    }

    protected function assertNothingStored(): void
    {
        $this->assertSame([], SpyCacheStore::$writes, 'nothing is written to the cache');
        $this->assertFalse(file_exists($this->fileCache), 'nothing is written to the file cache');
        $this->assertSame($this->storageBefore, $this->filesIn(storage_path()), 'nothing is written to storage');
    }

    protected function assertMatchesPattern(string $pattern, string $value): void
    {
        $this->assertSame(1, preg_match($pattern, $value), "{$value} does not match {$pattern}");
    }

    protected function sleeping(): array
    {
        $property = new \ReflectionProperty(LaraBug::class, 'sleeping');
        $property->setAccessible(true);

        return $property->getValue();
    }

    protected function filesIn(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $files[$file->getPathname()] = $file->getSize().'@'.$file->getMTime();
        }

        ksort($files);

        return $files;
    }
}
