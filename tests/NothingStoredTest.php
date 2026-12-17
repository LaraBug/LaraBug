<?php

namespace LaraBug\Tests;

use Exception;
use Carbon\Carbon;
use LaraBug\LaraBug;
use RuntimeException;
use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use Composer\Semver\Semver;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LaraBug\Logger\LogBuffer;
use Composer\InstalledVersions;
use Illuminate\Cache\Repository;
use Composer\Semver\VersionParser;
use GuzzleHttp\Handler\MockHandler;
use LaraBug\Requests\QueryExplainer;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Filesystem\Filesystem;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Illuminate\Foundation\Bootstrap\HandleExceptions;

/**
 * The package keeps nothing in the application: no file, no cache entry, on
 * any path a send can take. Every cache store is a spy that refuses writes,
 * and the application's storage directory is a fresh one that has to stay
 * empty.
 */
class NothingStoredTest extends TestCase
{
    protected string $storage;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $sent = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/larabug-nothing-stored-'.bin2hex(random_bytes(6));
        mkdir($this->storage, 0775, true);
        $this->app->useStoragePath($this->storage);

        SpyStore::$writes = [];

        $this->app['cache']->extend('spy', fn () => new Repository(new SpyStore()));

        config([
            'larabug.environments' => ['testing'],
            'larabug.server' => 'https://larabug.test/api/log',
            'cache.default' => 'spy',
            'cache.stores.spy' => ['driver' => 'spy'],
            'cache.stores.file' => ['driver' => 'spy'],
            'cache.stores.array' => ['driver' => 'spy'],
        ]);

        $this->app['cache']->forgetDriver(['spy', 'file', 'array']);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->storage);

        parent::tearDown();
    }

    #[Test]
    public function no_send_writes_a_file_or_a_cache_entry_whatever_the_server_answers()
    {
        $client = $this->client([
            new Response(200, ['Accept-Encoding' => 'gzip'], '{}'),
            new Response(404),
            new Response(200),
            new Response(422, [], '{}'),
            new Response(503, ['Retry-After' => '1']),
        ]);

        $laraBug = new LaraBug($client);

        $laraBug->handle(new Exception('Landed'));
        $laraBug->handle(new Exception('Landed'));
        $client->reportRequests(array_fill(0, 50, ['uri' => str_repeat('/orders', 10)]));
        $laraBug->handle(new Exception('Refused'));
        $client->reportCommands([['command' => 'inspire']]);

        Carbon::setTestNow(now()->addMinutes(2));

        $this->client([$this->unreachable()])->reportScheduledTasks([['task' => 'inspire']]);

        Carbon::setTestNow(now()->addMinutes(2));

        config(['larabug.slow_answer' => 0.02]);

        $this->client([$this->slowly(new Response(201))])->reportQueueDepth([['queue' => 'default']]);

        Carbon::setTestNow();

        $this->assertNothingStored();
    }

    #[Test]
    public function logs_deprecations_query_plans_and_javascript_reports_store_nothing()
    {
        $client = $this->client(array_fill(0, 10, new Response(503)));
        $this->app->instance(Client::class, $client);

        $logs = new LogBuffer($client, ['project_key' => 'project-key', 'logs' => ['max_retries' => 3]]);
        $logs->add(['message' => 'Line one']);
        $logs->flush();

        foreach (range(1, 3) as $occurrence) {
            (new HandleExceptions())->handleDeprecationError('Old thing is deprecated', base_path('app/Legacy.php'), 12, E_USER_DEPRECATED);
        }

        $this->app->terminate();

        $claim = \Closure::bind(fn (string $hash) => $this->claim($hash), $this->app[QueryExplainer::class], QueryExplainer::class);
        $claim('select-orders');
        $claim('select-orders');

        $this->postJson('/larabug-api/javascript-report', ['message' => 'boom'])->assertOk();

        $this->assertNothingStored();
    }

    #[Test]
    public function the_package_commands_and_schedule_store_nothing()
    {
        $this->app->instance(Client::class, $this->client([
            new Response(403, [], '{"error":"feature_disabled"}'),
            new Response(200, [], '{"skipped":"unchanged"}'),
        ]));

        $this->artisan('larabug:scan', ['--lock' => __DIR__.'/../composer.json'])->run();
        $this->artisan('larabug:scan', ['--lock' => __DIR__.'/../composer.json'])->run();
        $this->artisan('larabug:queue-depth')->run();
        $this->artisan('larabug:prune')->assertExitCode(0);
        $this->artisan('larabug:flush')->assertExitCode(0);

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $this->assertFalse($event->onOneServer, "{$event->command} keeps no mutex in the cache");
            $this->assertFalse($event->withoutOverlapping, "{$event->command} keeps no mutex in the cache");
        }

        $this->assertNothingStored();
    }

    #[Test]
    public function the_cve_request_trigger_stores_nothing()
    {
        $lockfile = sys_get_temp_dir().'/larabug-nothing-stored-'.bin2hex(random_bytes(6)).'.lock';
        file_put_contents($lockfile, json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']]]));
        $this->beforeApplicationDestroyed(fn () => @unlink($lockfile));

        config([
            'larabug.cve.enabled' => true,
            'larabug.cve.trigger' => 'both',
            'larabug.cve.npm' => false,
            'larabug.cve.lock_path' => $lockfile,
        ]);

        $client = $this->client([
            new Response(202, [], '{"queued":true}'),
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer,npm'], '{}'),
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{}'),
        ]);

        $this->app->instance(Client::class, $client);

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $client->reportCommands([['command' => 'inspire']]);
        $client->reportCommands([['command' => 'inspire']]);

        $this->assertCount(3, $this->sent, 'The install sent composer.lock, so the answers asking again in this process send nothing more');
        $this->assertNothingStored();
    }

    #[Test]
    public function the_source_never_writes_a_file_or_to_the_cache()
    {
        $writes = '/file_put_contents|fopen\(|fwrite|tempnam|tmpfile|sys_get_temp_dir|mkdir\(|touch\(|rename\(|copy\(|gzopen|SplFileObject|Storage::|Cache::|cache\(\)|RateLimiter|->lock\(|->onOneServer\(|->withoutOverlapping\(|->store\(|\[\'cache\'\]/';
        $deletes = '/unlink\(|rmdir\(/';

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../src', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $code = $this->withoutComments((string) file_get_contents($file->getPathname()));
            $name = $file->getFilename();

            $this->assertDoesNotMatchRegularExpression($writes, $code, "{$name} writes to disk or to the cache");

            if ($name !== 'Leftovers.php') {
                $this->assertDoesNotMatchRegularExpression($deletes, $code, "{$name} deletes files, which only the cleanup of earlier versions may");
            }
        }
    }

    #[Test]
    public function a_repeated_exception_is_sent_once_per_sleep_window_in_memory()
    {
        config(['larabug.sleep' => 60]);

        $client = $this->client([new Response(200), new Response(200)]);
        $laraBug = new LaraBug($client);

        $exception = new Exception('Again');

        $laraBug->handle($exception);
        $laraBug->handle($exception);

        $this->assertCount(1, $this->sent);

        Carbon::setTestNow(now()->addSeconds(61));

        try {
            $laraBug->handle($exception);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertCount(2, $this->sent);
        $this->assertNothingStored();
    }

    #[Test]
    public function the_sleep_window_forgets_the_oldest_exceptions_past_its_cap()
    {
        config(['larabug.sleep' => 60]);

        $laraBug = new LaraBug($this->client([]));
        $exception = fn (int $number) => ['host' => 'localhost', 'method' => 'GET', 'exception' => "Distinct {$number}", 'line' => 1, 'file' => 'app.php', 'class' => 'Exception'];

        foreach (range(1, 1001) as $number) {
            $laraBug->addExceptionToSleep($exception($number));
        }

        $this->assertFalse($laraBug->isSleepingException($exception(1)));
        $this->assertTrue($laraBug->isSleepingException($exception(2)));
        $this->assertTrue($laraBug->isSleepingException($exception(1001)));
    }

    #[Test]
    public function a_statement_is_explained_once_per_interval_in_memory_with_a_cap()
    {
        config(['larabug.queries.explain.interval' => 3600]);

        $claim = \Closure::bind(fn (string $hash) => $this->claim($hash), new QueryExplainer($this->app[\LaraBug\Requests\RequestMonitor::class]), QueryExplainer::class);

        $this->assertTrue($claim('first'));
        $this->assertFalse($claim('first'));

        foreach (range(1, 1000) as $number) {
            $claim("statement {$number}");
        }

        $this->assertTrue($claim('first'), 'The oldest claim is forgotten past the cap');
        $this->assertNothingStored();
    }

    #[Test]
    public function a_server_that_cannot_be_reached_holds_this_process_back_for_thirty_seconds()
    {
        $this->client([$this->unreachable()])->reportCommands([['command' => 'one']]);
        $this->client([new Response(200)])->reportCommands([['command' => 'two']]);

        $this->assertCount(1, $this->sent);

        Carbon::setTestNow(now()->addSeconds(31));

        try {
            $this->client([new Response(200)])->reportCommands([['command' => 'three']]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertCount(2, $this->sent);
    }

    #[Test]
    public function a_retry_after_on_a_5xx_is_honoured_up_to_ten_minutes()
    {
        $this->client([new Response(503, ['Retry-After' => '86400'])])->reportCommands([['command' => 'one']]);

        Carbon::setTestNow(now()->addSeconds(599));

        try {
            $this->client([new Response(200)])->reportCommands([['command' => 'two']]);
            $this->assertCount(1, $this->sent);

            Carbon::setTestNow(now()->addSeconds(2));

            $this->client([new Response(200)])->reportCommands([['command' => 'three']]);
            $this->assertCount(2, $this->sent);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_slow_answer_holds_this_process_back_too()
    {
        config(['larabug.slow_answer' => 0.02]);

        $this->client([$this->slowly(new Response(200))])->reportCommands([['command' => 'one']]);
        $this->client([new Response(200)])->reportCommands([['command' => 'two']]);

        $this->assertCount(1, $this->sent);
    }

    #[Test]
    public function a_new_process_does_not_inherit_the_pause()
    {
        $this->client([$this->unreachable()])->reportCommands([['command' => 'one']]);

        Client::resetPause();

        $this->client([new Response(200)])->reportCommands([['command' => 'two']]);

        $this->assertCount(2, $this->sent);
    }

    #[Test]
    public function a_log_batch_refused_with_a_5xx_is_retried_in_the_process_and_then_dropped()
    {
        $client = $this->client([new Response(503), new Response(503), new Response(503)]);

        $logs = new LogBuffer($client, ['project_key' => 'project-key', 'logs' => ['max_retries' => 3]]);
        $logs->add(['message' => 'Line one']);
        $logs->flush();

        $this->assertCount(3, $this->sent);
        $this->assertNothingStored();
    }

    #[Test]
    public function the_retry_buffer_settings_are_accepted_and_ignored()
    {
        config([
            'larabug.retry_buffer.enabled' => true,
            'larabug.retry_buffer.path' => "{$this->storage}/larabug/retry-buffer",
            'larabug.retry_buffer.max_events' => 10,
        ]);

        $this->client([new Response(503)])->reportCommands([['command' => 'inspire']]);

        $this->assertCount(1, $this->sent);
        $this->assertNothingStored();
    }

    #[Test]
    public function guzzle_is_required_at_a_version_past_the_advisories()
    {
        $constraint = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true)['require']['guzzlehttp/guzzle'];

        foreach (['7.16.2', '7.19.0', '8.5.1', '8.8.0'] as $affected) {
            $this->assertFalse(Semver::satisfies($affected, $constraint), "{$constraint} allows guzzle {$affected}");
        }

        $this->assertTrue(InstalledVersions::satisfies(new VersionParser(), 'guzzlehttp/guzzle', '^7.19.1 || ^8.8.1'));
    }

    protected function assertNothingStored(): void
    {
        $this->assertSame([], SpyStore::$writes, 'The package wrote to the application\'s cache');
        $this->assertSame(['.', '..'], scandir($this->storage), 'The package wrote to the application\'s storage');
    }

    /**
     * @param  array<int, mixed>  $answers
     */
    protected function client(array $answers): Client
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return new Client('login-key', 'project-key', new GuzzleClient(['handler' => $stack]));
    }

    protected function unreachable(): ConnectException
    {
        return new ConnectException('cURL error 7', new Request('POST', 'https://larabug.test/api/log'));
    }

    protected function slowly(Response $response): callable
    {
        return function () use ($response) {
            usleep(30_000);

            return $response;
        };
    }

    protected function withoutComments(string $code): string
    {
        $tokens = array_filter(
            token_get_all($code),
            fn ($token) => ! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
        );

        return implode('', array_map(fn ($token) => is_array($token) ? $token[1] : $token, $tokens));
    }
}

/**
 * A cache store that records every write and refuses it.
 */
class SpyStore implements Store
{
    /** @var array<int, string> */
    public static array $writes = [];

    public function get($key)
    {
        return null;
    }

    public function many(array $keys)
    {
        return array_fill_keys($keys, null);
    }

    public function put($key, $value, $seconds)
    {
        return $this->refuse('put', $key);
    }

    public function putMany(array $values, $seconds)
    {
        return $this->refuse('putMany', implode(',', array_keys($values)));
    }

    public function increment($key, $value = 1)
    {
        return $this->refuse('increment', $key);
    }

    public function decrement($key, $value = 1)
    {
        return $this->refuse('decrement', $key);
    }

    public function forever($key, $value)
    {
        return $this->refuse('forever', $key);
    }

    public function touch($key, $seconds)
    {
        return $this->refuse('touch', $key);
    }

    public function forget($key)
    {
        return $this->refuse('forget', $key);
    }

    public function flush()
    {
        return $this->refuse('flush', '*');
    }

    public function getPrefix()
    {
        return '';
    }

    protected function refuse(string $operation, string $key): bool
    {
        static::$writes[] = "{$operation} {$key}";

        throw new RuntimeException("The package wrote to the cache: {$operation} {$key}");
    }
}
