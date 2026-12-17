<?php

namespace LaraBug\Tests;

use LaraBug\Http\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use LaraBug\Support\Leftovers;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Filesystem\Filesystem;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class LeftoversTest extends TestCase
{
    protected string $storage;

    protected string $cache;

    public function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/larabug-leftovers-'.bin2hex(random_bytes(6));
        $this->cache = "{$this->storage}/framework/cache/data";

        mkdir($this->cache, 0775, true);

        $this->app->useStoragePath($this->storage);

        config([
            'cache.default' => 'file',
            'cache.stores.file' => ['driver' => 'file', 'path' => $this->cache],
            'larabug.retry_buffer.path' => "{$this->storage}/larabug/retry-buffer",
        ]);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+w '.escapeshellarg($this->storage));

        (new Filesystem())->deleteDirectory($this->storage);

        parent::tearDown();
    }

    #[Test]
    public function everything_earlier_versions_kept_in_storage_larabug_is_removed()
    {
        $this->earlierVersionStorage();

        $removed = Leftovers::prune();

        $this->assertCount(7, $removed);
        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
    }

    #[Test]
    public function a_retry_buffer_moved_elsewhere_loses_only_the_files_it_named()
    {
        $moved = "{$this->storage}/app/shared";
        mkdir($moved, 0775, true);
        config(['larabug.retry_buffer.path' => $moved]);

        $ours = [
            sprintf('%s/%010d.000000-deadbeef-telemetry.json', $moved, time() - 60),
            sprintf('%s/%010d.000000-cafebabe.json', $moved, time() - 60),
            sprintf('%s/%010d.123456-0badf00d-issues.tmp', $moved, time() - 60),
            "{$moved}/.retry-after",
            "{$moved}/.retry-after.0badf00d.tmp",
            "{$moved}/.lock",
        ];

        $theirs = ["{$moved}/config.json", "{$moved}/1700000000.json", "{$moved}/export.tmp", "{$moved}/.env"];

        foreach ([...$ours, ...$theirs] as $file) {
            file_put_contents($file, '{}');
        }

        Leftovers::prune();

        foreach ($ours as $file) {
            $this->assertFileDoesNotExist($file);
        }

        foreach ($theirs as $file) {
            $this->assertFileExists($file);
        }

        $this->assertDirectoryExists($moved);
    }

    #[Test]
    public function the_sleep_markers_of_earlier_versions_are_removed_from_the_cache()
    {
        $md5Marker = $this->cacheEntry('larabug.'.md5('localhost_GET_Boom_12_app.php_Exception'), 'larabug.'.md5('localhost_GET_Boom_12_app.php_Exception'));
        $slugMarker = $this->cacheEntry('larabug.localhost-get-boom-12-app-php-exception', 'larabug.localhost-get-boom-12-app-php-exception');

        Leftovers::prune();

        $this->assertFileDoesNotExist($md5Marker);
        $this->assertFileDoesNotExist($slugMarker);
        $this->assertDirectoryExists(dirname($md5Marker), 'The application may be about to write into it');
    }

    #[Test]
    public function the_cve_entries_of_earlier_versions_are_removed_from_the_cache()
    {
        $entries = [
            $this->cacheEntry('larabug.cve.last_sent_hash', str_repeat('a', 64)),
            $this->cacheEntry('larabug.cve.last_sent_npm_hash', str_repeat('b', 64)),
            $this->cacheEntry('larabug.cve.last_sent_at', 1797000000),
            $this->cacheEntry('larabug.cve.backoff_until', 1797000000),
            $this->cacheEntry('larabug.cve.trigger_lock', 'owner'),
        ];

        Leftovers::prune();

        foreach ($entries as $entry) {
            $this->assertFileDoesNotExist($entry);
        }
    }

    #[Test]
    public function entries_written_by_laravels_own_file_store_are_recognised()
    {
        $store = new Repository(new FileStore(new Filesystem(), $this->cache));
        $sleepKey = 'larabug.'.md5('localhost_GET_Boom_12_app.php_Exception');

        $store->put($sleepKey, $sleepKey, 60);
        $store->put('larabug.cve.last_sent_at', time(), 86400);
        $store->add('larabug:explain:'.sha1('select'), 1, 3600);
        $store->put('orders.count', 42, 60);

        $removed = Leftovers::prune();

        $this->assertCount(2, $removed);
        $this->assertNull($store->get($sleepKey));
        $this->assertNull($store->get('larabug.cve.last_sent_at'));
        $this->assertSame(1, $store->get('larabug:explain:'.sha1('select')));
        $this->assertSame(42, $store->get('orders.count'));
    }

    #[Test]
    public function nothing_that_is_not_provably_the_packages_is_touched_in_the_cache()
    {
        $kept = [
            'an entry of the application' => $this->cacheEntry('orders.count', 42),
            'a counter like the package\'s EXPLAIN claims' => $this->cacheEntry('larabug:explain:'.sha1('select'), 1),
            'a deprecation counter' => $this->cacheEntry('larabug:deprecations:abc:count', 7),
            'a value naming a sleep marker under another key' => $this->cacheEntry('last-report', 'larabug.'.md5('x')),
            'a value that is its own key but not the package\'s' => $this->cacheEntry('session-token', 'session-token'),
            'a sleep marker under a file name that is not its sha1' => $this->cacheEntryAt(sha1('other'), 'larabug.'.md5('y')),
        ];

        file_put_contents("{$this->cache}/README", 'not an entry');

        Leftovers::prune();

        foreach ($kept as $what => $entry) {
            $this->assertFileExists($entry, $what);
        }

        $this->assertFileExists("{$this->cache}/README");
    }

    #[Test]
    public function every_file_cache_store_is_looked_in_and_no_other_driver()
    {
        $deprecations = "{$this->storage}/framework/cache/deprecations";
        mkdir($deprecations, 0775, true);

        config(['cache.stores.deprecations' => ['driver' => 'file', 'path' => $deprecations]]);
        config(['cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache']]);

        $marker = $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'), $deprecations);

        Leftovers::prune();

        $this->assertFileDoesNotExist($marker);
    }

    #[Test]
    public function a_dry_run_lists_everything_and_removes_nothing()
    {
        $this->earlierVersionStorage();
        $marker = $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'));

        $this->artisan('larabug:prune --dry-run')
            ->expectsOutputToContain('Would remove ')
            ->expectsOutput('[LaraBug] 8 files would be removed, nothing was removed')
            ->assertExitCode(0);

        $this->assertFileExists($marker);
        $this->assertDirectoryExists("{$this->storage}/larabug/retry-buffer");
    }

    #[Test]
    public function the_command_removes_what_it_lists()
    {
        $this->earlierVersionStorage();
        $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'));

        $this->artisan('larabug:prune')
            ->expectsOutput('[LaraBug] Removed 8 files')
            ->assertExitCode(0);

        $this->artisan('larabug:prune')
            ->expectsOutput('[LaraBug] Removed 0 files')
            ->assertExitCode(0);
    }

    #[Test]
    public function the_deprecated_flush_command_runs_the_cleanup()
    {
        $this->earlierVersionStorage();

        $this->artisan('larabug:flush')
            ->expectsOutputToContain('larabug:flush is deprecated')
            ->expectsOutput('[LaraBug] Removed 7 files')
            ->assertExitCode(0);
    }

    #[Test]
    public function an_upgrade_cleans_up_without_a_schedule()
    {
        $this->earlierVersionStorage();
        $marker = $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'));

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
        $this->assertFileDoesNotExist($marker);
    }

    #[Test]
    public function other_commands_finishing_clean_up_nothing()
    {
        $this->earlierVersionStorage();

        $this->app['events']->dispatch(new CommandFinished('migrate', new ArrayInput([]), new NullOutput(), 0));

        $this->assertDirectoryExists("{$this->storage}/larabug");
    }

    #[Test]
    public function nothing_left_means_nothing_to_do()
    {
        $this->assertSame([], Leftovers::prune());
    }

    #[Test]
    public function a_read_only_application_never_sees_the_cleanup_fail()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root writes to a read-only directory regardless of its mode.');
        }

        $this->earlierVersionStorage();
        $marker = $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'));

        exec('chmod -R a-w '.escapeshellarg($this->storage));

        $this->assertSame([], Leftovers::prune());

        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));

        $this->assertFileExists($marker);
    }

    #[Test]
    public function what_an_old_release_wrote_during_a_zero_downtime_deploy_is_removed_before_the_first_send()
    {
        $this->earlierVersionStorage();
        $marker = $this->cacheEntry('larabug.'.md5('x'), 'larabug.'.md5('x'));

        $response = $this->client()->reportCommands([['command' => 'inspire']]);

        $this->assertSame(200, $response?->getStatusCode());
        $this->assertDirectoryDoesNotExist("{$this->storage}/larabug");
        $this->assertFileDoesNotExist($marker);
    }

    #[Test]
    public function a_process_looks_for_leftovers_once()
    {
        $client = $this->client();

        $client->reportCommands([['command' => 'inspire']]);

        mkdir("{$this->storage}/larabug");
        file_put_contents("{$this->storage}/larabug/accepts-gzip", 'https://www.larabug.com/api/log');

        $client->reportCommands([['command' => 'inspire']]);

        $this->assertFileExists("{$this->storage}/larabug/accepts-gzip");
    }

    #[Test]
    public function leftovers_that_cannot_be_removed_do_not_stop_the_send()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root writes to a read-only directory regardless of its mode.');
        }

        $this->earlierVersionStorage();
        chmod("{$this->storage}/larabug", 0555);

        $response = $this->client()->reportCommands([['command' => 'inspire']]);

        $this->assertSame(200, $response?->getStatusCode());
        $this->assertFileExists("{$this->storage}/larabug/accepts-gzip");
    }

    protected function client(): Client
    {
        $answers = new MockHandler([new Response(200), new Response(200)]);

        return new Client('login-key', 'project-key', new GuzzleClient(['handler' => HandlerStack::create($answers)]));
    }

    /**
     * What 4.0 to 4.3 left in storage/larabug: two events, a write that never
     * finished, the pause and the lock, and the two state files.
     */
    protected function earlierVersionStorage(): void
    {
        $buffer = "{$this->storage}/larabug/retry-buffer";
        mkdir($buffer, 0775, true);

        file_put_contents(sprintf('%s/%010d.000000-deadbeef-telemetry.json', $buffer, time() - 60), '{}');
        file_put_contents(sprintf('%s/%010d.000000-cafebabe-issues.json', $buffer, time() - 30), '{}');
        file_put_contents(sprintf('%s/%010d.000000-0badf00d-issues.tmp', $buffer, time() - 7200), '{');
        file_put_contents("{$buffer}/.retry-after", (string) (time() - 60));
        touch("{$buffer}/.lock");
        file_put_contents("{$this->storage}/larabug/accepts-gzip", 'https://www.larabug.com/api/log');
        file_put_contents("{$this->storage}/larabug/cve-settled", (time() + 3600)."\ncomposer_lock:1:2:3");
    }

    /**
     * An entry the way Laravel's file store writes it: named after the sha1
     * of its key, two directories deep, the expiry and then the value.
     */
    protected function cacheEntry(string $key, mixed $value, ?string $directory = null): string
    {
        return $this->cacheEntryAt(sha1($key), $value, $directory);
    }

    protected function cacheEntryAt(string $hash, mixed $value, ?string $directory = null): string
    {
        $path = sprintf('%s/%s/%s/%s', $directory ?? $this->cache, substr($hash, 0, 2), substr($hash, 2, 2), $hash);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, (time() - 86400).serialize($value));

        return $path;
    }
}
