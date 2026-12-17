<?php

namespace LaraBug\Tests;

use Exception;
use Carbon\Carbon;
use LaraBug\LaraBug;
use ReflectionClass;
use GuzzleHttp\Client;
use Illuminate\Support\Str;
use GuzzleHttp\Psr7\Response;
use LaraBug\Support\SdkCache;
use LaraBug\Cve\RequestTrigger;
use LaraBug\Support\StoragePruner;
use LaraBug\Tests\Mocks\CveClient;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Support\Facades\Cache;
use LaraBug\Tests\Mocks\LaraBugClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;

class StorageLeftoversTest extends TestCase
{
    /** @var string */
    protected $cacheDirectory;

    protected function getEnvironmentSetUp($app)
    {
        $this->cacheDirectory = sys_get_temp_dir().'/larabug-storage-'.uniqid();

        $app['config']->set('cache.default', 'file');
        $app['config']->set('cache.stores.file', ['driver' => 'file', 'path' => $this->cacheDirectory]);
        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.sleep', 60);
    }

    public function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-01-01 00:00:00');

        $this->resetCveTrigger();
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        $this->resetCveTrigger();

        $this->removeDirectory($this->cacheDirectory);

        parent::tearDown();
    }

    /** @test */
    public function sleep_markers_live_in_larabugs_own_directory_on_the_file_cache()
    {
        $this->larabug()->handle(new Exception('Order 1 not found'));

        $this->assertSame([], $this->applicationEntries());
        $this->assertCount(1, $this->ownMarkers());
    }

    /** @test */
    public function sleep_markers_still_keep_a_repeated_exception_from_being_sent_again()
    {
        $larabug = $this->larabug($client = new LaraBugClient('login', 'project'));

        $larabug->handle($exception = new Exception('Order 1 not found'));
        $larabug->handle($exception);

        $client->assertRequestsSent(1);

        Carbon::setTestNow('2026-01-01 00:01:01');

        $larabug->handle($exception);

        $client->assertRequestsSent(2);
    }

    /** @test */
    public function expired_sleep_markers_of_one_off_exceptions_are_deleted()
    {
        $larabug = $this->larabug();

        $exceptions = [];

        for ($i = 1; $i <= 5; $i++) {
            $larabug->handle($exceptions[] = new Exception("Order {$i} not found"));
        }

        $this->assertCount(5, $this->ownMarkers());

        // Before the fix all five stayed on disk for good, since the file cache
        // only deletes an expired entry when the same key is read again.
        Carbon::setTestNow('2026-01-02 00:00:00');

        $larabug->handle($latest = new Exception('Order 99 not found'));

        $this->assertCount(1, $this->ownMarkers());
        $this->assertSame([$latest], $this->sleeping($larabug, [$exceptions[0], $latest]));
    }

    /** @test */
    public function the_directory_is_kept_within_its_number_of_files()
    {
        $this->app->instance(StoragePruner::class, new SmallStoragePruner());

        $larabug = $this->larabug();

        for ($i = 1; $i <= 10; $i++) {
            Carbon::setTestNow(Carbon::now()->addSeconds(1));

            $larabug->handle(new Exception("Order {$i} not found"));
        }

        $this->assertCount(10, $this->ownMarkers());

        $this->app->make(StoragePruner::class)->prune(false, false);

        $this->assertCount(3, $this->ownMarkers());
    }

    /** @test */
    public function the_directory_is_kept_within_its_number_of_bytes()
    {
        $pruner = new class extends StoragePruner {
            protected static int $maxBytes = 300;
        };

        $cache = SdkCache::repository();

        for ($i = 1; $i <= 20; $i++) {
            $cache->put("larabug.{$i}", str_repeat('x', 40), 600);
        }

        $pruner->prune(false, false);

        $bytes = array_sum(array_map('filesize', $this->ownEntries()));

        $this->assertLessThanOrEqual(300, $bytes);
        $this->assertGreaterThan(0, $bytes);
    }

    /** @test */
    public function a_partly_written_entry_is_left_a_minute_and_then_deleted()
    {
        $path = $this->ownPath('larabug.partial');
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, '17');

        $pruner = new StoragePruner();

        $this->assertSame([], $pruner->prune(false, false));

        touch($path, time() - 120);

        $this->assertSame([$path], $pruner->prune(false, false));
        $this->assertFalse(file_exists($path));
    }

    /** @test */
    public function emptied_directories_are_removed_too()
    {
        $this->larabug()->handle(new Exception('Order 1 not found'));

        // A month on, the pruner's own bookkeeping has expired as well.
        Carbon::setTestNow('2026-03-01 00:00:00');

        (new StoragePruner())->prune(false, false);

        $this->assertSame([], $this->ownEntries());
        $this->assertSame(['.', '..'], scandir(SdkCache::directory()));
    }

    /** @test */
    public function pruners_running_at_once_in_several_workers_do_not_get_in_each_others_way()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $first = new class extends StoragePruner {
            public function deleteNow(array $paths): array
            {
                return $this->delete($paths, false, true);
            }
        };

        // Both found the same files; the second worker deleted them first.
        $found = $first->prune(true);
        $deletedBySecond = (new StoragePruner())->prune();

        $this->assertCount(5, $deletedBySecond);
        $this->assertSame([], $first->deleteNow($found));
        $this->assertNoneExist($leftovers);
    }

    /** @test */
    public function no_marker_is_written_when_the_send_never_reached_larabug()
    {
        $client = new \LaraBug\Http\Client('login', 'project');
        $client->setGuzzleHttpClient(new Client([
            'handler' => MockHandler::createWithMiddleware([
                new ConnectException('timed out', new GuzzleRequest('POST', 'https://www.larabug.com/api/log')),
                new Exception('boom'),
            ]),
        ]));

        $larabug = $this->larabug($client);

        $this->assertFalse($larabug->handle(new Exception('Order 1 not found')));
        $this->assertFalse($larabug->handle(new Exception('Order 2 not found')));

        $this->assertSame([], $this->ownEntries());
        $this->assertSame([], $this->applicationEntries());
    }

    /** @test */
    public function a_marker_written_for_a_refused_report_is_deleted_like_any_other()
    {
        // A missing LB_KEY or an endpoint answering 4xx or 5xx still gets a
        // marker, which keeps the same exception from being retried right away.
        $client = new \LaraBug\Http\Client('', '');
        $client->setGuzzleHttpClient(new Client([
            'handler' => MockHandler::createWithMiddleware([new Response(401, [], '{}')]),
        ]));

        $this->larabug($client)->handle(new Exception('Order 1 not found'));

        $this->assertCount(1, $this->ownMarkers());

        Carbon::setTestNow('2026-01-02 00:00:00');

        (new StoragePruner())->prune(false, false);

        $this->assertSame([], $this->ownMarkers());
    }

    /** @test */
    public function nothing_is_written_when_larabug_is_off_for_the_environment_or_sleep_is_zero()
    {
        $this->app['config']['larabug.environments'] = ['production'];

        $this->larabug()->handle(new Exception('Order 1 not found'));

        $this->app['config']['larabug.environments'] = ['testing'];
        $this->app['config']['larabug.sleep'] = 0;

        $this->larabug()->handle(new Exception('Order 2 not found'));

        $this->assertFalse(is_dir($this->cacheDirectory));
    }

    /** @test */
    public function a_read_only_cache_does_not_turn_a_delivered_report_into_a_failed_one()
    {
        $this->skipWhenRoot();

        mkdir($this->cacheDirectory, 0555);

        $larabug = $this->larabug($client = new LaraBugClient('login', 'project'));

        $response = $larabug->handle(new Exception('Order 1 not found'));

        $client->assertRequestsSent(1);
        $this->assertSame(LaraBugClient::RESPONSE_ID, $response->id);
        $this->assertSame(LaraBugClient::RESPONSE_ID, $larabug->getLastExceptionId());
    }

    /** @test */
    public function pruning_a_read_only_cache_fails_silently()
    {
        $this->skipWhenRoot();

        $this->larabug()->handle(new Exception('Order 1 not found'));

        Carbon::setTestNow('2026-01-02 00:00:00');

        $entries = $this->ownEntries();

        $this->chmodTree(SdkCache::directory(), 0555);

        $pruner = new StoragePruner();

        $this->assertSame([], $pruner->prune());
        $pruner->pruneIfDue();
        $this->assertSame($entries, $this->ownEntries());
    }

    /** @test */
    public function the_cve_triggers_keys_live_in_larabugs_own_directory()
    {
        $lockPath = $this->cacheDirectory.'-composer.lock';
        file_put_contents($lockPath, json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']]]));

        $this->app['config']['larabug.cve.enabled'] = true;
        $this->app['config']['larabug.cve.lock_path'] = $lockPath;
        $this->app->instance(\LaraBug\Http\Client::class, new CveClient());

        $this->app->make(RequestTrigger::class)->maybeTrigger();

        unlink($lockPath);

        $this->assertSame([], $this->applicationEntries());
        $this->assertNotNull(SdkCache::repository()->get('larabug.cve.last_sent_hash'));

        // Turned off later, they expire and go with the next prune.
        Carbon::setTestNow('2026-01-03 00:00:00');

        (new StoragePruner())->prune(false, false);

        $this->assertSame([], $this->ownEntries());
    }

    /** @test */
    public function leftovers_of_earlier_versions_are_deleted_and_nothing_of_the_application()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();
        $application = $this->writeApplicationEntries();

        $deleted = (new StoragePruner())->prune();

        sort($deleted);
        sort($leftovers);

        $this->assertSame($leftovers, $deleted);

        $this->assertNoneExist($leftovers);

        foreach ($application as $key => $value) {
            $this->assertSame($value, Cache::get($key));
        }

        // Emptied directories among the application's own stay, since it may
        // be about to write into one of them.
        foreach ($leftovers as $path) {
            $this->assertDirectoryExists(dirname($path));
        }
    }

    /** @test */
    public function a_dry_run_lists_the_leftovers_and_deletes_nothing()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $listed = (new StoragePruner())->prune(true);

        sort($listed);
        sort($leftovers);

        $this->assertSame($leftovers, $listed);

        $this->assertAllExist($leftovers);
    }

    /** @test */
    public function the_command_lists_in_a_dry_run_and_deletes_without_one()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->artisan('larabug:prune', ['--dry-run' => true])
            ->expectsOutput($leftovers[0])
            ->expectsOutput('Would delete 5 files.')
            ->assertExitCode(0);

        $this->assertAllExist($leftovers);

        $this->artisan('larabug:prune')
            ->expectsOutput('Deleted 5 files.')
            ->assertExitCode(0);

        $this->assertNoneExist($leftovers);

        $this->artisan('larabug:prune')
            ->expectsOutput('Deleted 0 files.')
            ->assertExitCode(0);
    }

    /** @test */
    public function leftovers_of_earlier_versions_are_deleted_automatically_once()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $pruner = new StoragePruner();
        $pruner->pruneIfDue();

        $this->assertNoneExist($leftovers);

        // Searching the application's whole cache is not repeated on every
        // prune, only once the month has passed.
        $again = $this->writeLeftoversOfEarlierVersions();

        Carbon::setTestNow('2026-01-01 00:05:00');
        $pruner->pruneIfDue();

        $this->assertAllExist($again);

        Carbon::setTestNow('2026-02-01 00:00:00');
        $pruner->pruneIfDue();

        $this->assertNoneExist($again);
    }

    /** @test */
    public function prunes_run_after_requests_and_commands_on_a_lottery()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->app->instance(StoragePruner::class, new LosingStoragePruner());
        $this->app->terminate();

        $this->assertAllExist($leftovers);
        $this->assertSame([], $this->ownEntries(), 'a lost lottery touches nothing');

        $this->app->instance(StoragePruner::class, new WinningStoragePruner());
        $this->app->terminate();

        $this->assertNoneExist($leftovers);
    }

    /** @test */
    public function larabugs_directory_is_emptied_once_the_application_leaves_the_file_cache()
    {
        $this->larabug()->handle(new Exception('Order 1 not found'));

        $own = SdkCache::directory();

        $this->app['config']['cache.default'] = 'array';

        $this->assertNull(SdkCache::directory());

        (new StoragePruner())->prune();

        $this->assertFalse(file_exists($own));
    }

    /** @test */
    public function other_cache_drivers_are_used_as_they_are()
    {
        $this->app['config']['cache.default'] = 'array';

        $larabug = $this->larabug();
        $larabug->handle($exception = new Exception('Order 1 not found'));

        $this->assertSame(Cache::store('array'), SdkCache::repository());
        $this->assertSame([$exception], $this->sleeping($larabug, [$exception]));
        $this->assertFalse(is_dir($this->cacheDirectory));
    }

    /**
     * Sleep markers in both key formats 3.x used, and the CVE trigger's keys,
     * all where earlier versions wrote them: among the application's entries.
     *
     * @return string[]
     */
    protected function writeLeftoversOfEarlierVersions(): array
    {
        $store = Cache::store('file');

        $slug = 'larabug.'.Str::slug('localhost_GET_SQLSTATE[42S22]: Column not found_12_/app/Order.php_Illuminate\Database\QueryException');
        $md5 = 'larabug.'.md5('localhost_GET_Order 1 not found_12_/app/Order.php_Exception');

        // 3.0 to 3.8.1, still sleeping; 3.8.2 on, long expired.
        $store->put($slug, $slug, 60);
        Carbon::setTestNow(Carbon::now()->subDays(30));
        $store->put($md5, $md5, 60);
        Carbon::setTestNow(Carbon::now()->addDays(30));

        $store->put('larabug.cve.last_sent_hash', str_repeat('a', 64), 86400);
        $store->put('larabug.cve.last_sent_at', time(), 86400);
        $store->put('larabug.cve.backoff_until', time(), 3600);

        return array_map(function ($key) {
            return $this->applicationPath($key);
        }, [$slug, $md5, 'larabug.cve.last_sent_hash', 'larabug.cve.last_sent_at', 'larabug.cve.backoff_until']);
    }

    /**
     * Entries of the application's own that look close to LaraBug's.
     */
    protected function writeApplicationEntries(): array
    {
        $entries = [
            'settings' => ['theme' => 'dark'],
            'larabug.settings' => 'larabug.something-else',
            'mirror' => 'larabug.'.md5('x'),
            'counter' => 3,
        ];

        foreach ($entries as $key => $value) {
            Cache::put($key, $value, 600);
        }

        return $entries;
    }

    protected function larabug($client = null): LaraBug
    {
        return new LaraBug($client ?: new LaraBugClient('login', 'project'));
    }

    /**
     * @param Exception[] $exceptions
     * @return Exception[] Those a repeat of would not be sent.
     */
    protected function sleeping(LaraBug $larabug, array $exceptions): array
    {
        return array_values(array_filter($exceptions, function ($exception) use ($larabug) {
            return $larabug->isSleepingException($larabug->getExceptionData($exception));
        }));
    }

    protected function ownPath(string $key): string
    {
        $hash = sha1($key);

        return SdkCache::directoryIn($this->cacheDirectory).'/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$hash;
    }

    protected function applicationPath(string $key): string
    {
        $hash = sha1($key);

        return $this->cacheDirectory.'/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$hash;
    }

    /**
     * LaraBug's entries without the pruner's own bookkeeping.
     */
    protected function ownMarkers(): array
    {
        $bookkeeping = [$this->ownPath('larabug.storage.pruned_at'), $this->ownPath('larabug.storage.legacy_pruned_at')];

        return array_values(array_diff($this->ownEntries(), $bookkeeping));
    }

    protected function assertAllExist(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertTrue(file_exists($path), "{$path} is gone");
        }
    }

    protected function assertNoneExist(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertFalse(file_exists($path), "{$path} is still there");
        }
    }

    protected function ownEntries(): array
    {
        return $this->filesIn(SdkCache::directoryIn($this->cacheDirectory));
    }

    protected function applicationEntries(): array
    {
        return array_values(array_filter($this->filesIn($this->cacheDirectory), function ($path) {
            return strpos($path, SdkCache::directoryIn($this->cacheDirectory)) !== 0;
        }));
    }

    protected function filesIn(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }

    protected function chmodTree(string $directory, int $mode): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                chmod($item->getPathname(), $mode);
            }
        }

        chmod($directory, $mode);
    }

    protected function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $this->chmodTree($directory, 0755);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }

    protected function skipWhenRoot(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root writes to read-only directories.');
        }
    }

    protected function resetCveTrigger(): void
    {
        $reflection = new ReflectionClass(RequestTrigger::class);

        foreach (['cachedPayload' => null, 'alreadyFired' => false] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setAccessible(true);
            $property->setValue(null, $value);
        }
    }
}

class SmallStoragePruner extends StoragePruner
{
    protected static int $maxFiles = 3;
}

class LosingStoragePruner extends StoragePruner
{
    protected function winsLottery(): bool
    {
        return false;
    }
}

class WinningStoragePruner extends StoragePruner
{
    protected function winsLottery(): bool
    {
        return true;
    }
}
