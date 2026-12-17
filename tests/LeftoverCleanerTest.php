<?php

namespace LaraBug\Tests;

use Carbon\Carbon;
use RuntimeException;
use LaraBug\Http\Client;
use Illuminate\Support\Str;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Handler\MockHandler;
use LaraBug\Support\LeftoverCleaner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class LeftoverCleanerTest extends TestCase
{
    /** @var string */
    protected $cacheDirectory;

    protected function getEnvironmentSetUp($app)
    {
        $this->cacheDirectory = sys_get_temp_dir().'/larabug-leftovers-'.uniqid();

        $app['config']->set('cache.default', 'file');
        $app['config']->set('cache.stores.file', ['driver' => 'file', 'path' => $this->cacheDirectory]);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        $this->removeDirectory($this->cacheDirectory);

        parent::tearDown();
    }

    /** @test */
    public function it_deletes_what_earlier_versions_left_and_nothing_of_the_application()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();
        $application = $this->writeApplicationEntries();

        $deleted = (new LeftoverCleaner())->clean();

        $this->assertSameFiles($leftovers, $deleted);
        $this->assertNoneExist($leftovers);

        foreach ($application as $key => $value) {
            $this->assertSame($value, Cache::get($key));
        }

        // The application may be about to write into a directory this emptied.
        foreach ($leftovers as $path) {
            $this->assertTrue(is_dir(dirname($path)));
        }
    }

    /** @test */
    public function a_dry_run_lists_the_leftovers_and_deletes_nothing()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->assertSameFiles($leftovers, (new LeftoverCleaner())->clean(true));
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
    public function it_runs_after_package_discover_which_composer_runs_on_every_install_and_update()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->finishCommand('migrate');

        $this->assertAllExist($leftovers);

        $this->finishCommand('package:discover');

        $this->assertNoneExist($leftovers);
    }

    /** @test */
    public function it_does_nothing_when_no_file_cache_is_configured_or_its_directory_is_missing()
    {
        $this->assertSame([], (new LeftoverCleaner())->clean());
        $this->assertFalse(file_exists($this->cacheDirectory), 'nothing is created');

        $this->writeLeftoversOfEarlierVersions();

        $this->app['config']['cache.stores'] = ['array' => ['driver' => 'array']];

        $this->assertSame([], (new LeftoverCleaner())->clean());
    }

    /** @test */
    public function it_fails_silently_on_a_read_only_cache()
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root writes to read-only directories.');
        }

        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->chmodTree($this->cacheDirectory, 0555);

        $this->assertSame([], (new LeftoverCleaner())->clean());
        $this->finishCommand('package:discover');

        $this->assertAllExist($leftovers);
    }

    /** @test */
    public function cleaners_running_at_once_do_not_get_in_each_others_way()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $first = new LeftoverCleaner();

        // Both found the same files; the second deleted them first.
        $found = $first->clean(true);

        $this->assertCount(5, (new LeftoverCleaner())->clean());
        $this->assertSame([], $first->clean());
        $this->assertCount(5, $found);
        $this->assertNoneExist($leftovers);
    }

    /**
     * During a zero-downtime deploy the old release keeps serving after the
     * new one cleaned up, and can write the same entries again.
     *
     * @test
     */
    public function the_first_send_of_a_process_deletes_what_an_older_release_wrote_since()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();
        $application = $this->writeApplicationEntries();

        $this->assertSame(200, $this->send()->getStatusCode());

        $this->assertNoneExist($leftovers);

        foreach ($application as $key => $value) {
            $this->assertSame($value, Cache::get($key));
        }

        // Once per process: the next send does not look again.
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->send();

        $this->assertAllExist($leftovers);
    }

    /** @test */
    public function on_a_web_request_it_looks_once_the_response_is_out()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $_SERVER['LARAVEL_OCTANE'] = '1';

        try {
            $this->send();

            $this->assertAllExist($leftovers);

            $this->app->terminate();
        } finally {
            unset($_SERVER['LARAVEL_OCTANE']);
        }

        $this->assertNoneExist($leftovers);
    }

    /** @test */
    public function the_first_send_only_looks_when_the_default_store_is_a_file_store()
    {
        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->app['config']['cache.default'] = 'array';

        $this->send();

        $this->assertAllExist($leftovers);
    }

    /** @test */
    public function a_process_that_cleaned_after_package_discover_does_not_look_again_on_its_first_send()
    {
        $this->finishCommand('package:discover');

        $leftovers = $this->writeLeftoversOfEarlierVersions();

        $this->send();

        $this->assertAllExist($leftovers);
    }

    /** @test */
    public function a_failing_cleanup_never_affects_the_send()
    {
        $this->app->instance(LeftoverCleaner::class, new class extends LeftoverCleaner {
            public function cleanOncePerProcess(): void
            {
                throw new RuntimeException('disk gone');
            }
        });

        $this->assertSame(200, $this->send()->getStatusCode());
    }

    protected function send()
    {
        $client = new Client('login', 'project');
        $client->setGuzzleHttpClient(new \GuzzleHttp\Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], '{"id":"1"}')])),
        ]));

        return $client->report(['exception' => 'Order 1 not found']);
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
        Carbon::setTestNow();

        $store->put('larabug.cve.last_sent_hash', str_repeat('a', 64), 86400);
        $store->put('larabug.cve.last_sent_at', time(), 86400);
        $store->put('larabug.cve.backoff_until', time(), 3600);

        return array_map(function ($key) {
            $hash = sha1($key);

            return $this->cacheDirectory.'/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$hash;
        }, [$slug, $md5, 'larabug.cve.last_sent_hash', 'larabug.cve.last_sent_at', 'larabug.cve.backoff_until']);
    }

    /**
     * Entries of the application's own, some of them close to LaraBug's.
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

    protected function finishCommand(string $command): void
    {
        event(new CommandFinished($command, new ArrayInput([]), new NullOutput(), 0));
    }

    protected function assertSameFiles(array $expected, array $actual): void
    {
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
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
}
