<?php

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use LaraBug\Cve\LockfileSender;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Console\Scheduling\Event;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Scheduling\Schedule;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Without a scheduler and without storing anything, composer.lock reaches
 * LaraBug after every composer install or update, and whenever LaraBug's
 * response to a report says it has had none from the project for a day.
 */
class LockfileTriggerTest extends TestCase
{
    /** @var string */
    protected $lockPath;

    /** @var string */
    protected $trigger = 'both';

    /** @var array */
    protected $history = [];

    protected function getEnvironmentSetUp($app)
    {
        $this->lockPath = $this->lockPath ?: sys_get_temp_dir().'/larabug-lockfile-'.uniqid().'.lock';

        file_put_contents($this->lockPath, json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']],
        ]));

        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.cve.enabled', true);
        $app['config']->set('larabug.cve.trigger', $this->trigger);
        $app['config']->set('larabug.cve.lock_path', $this->lockPath);

        // Artisan builds the console kernel before the providers boot, and up
        // to Laravel 10 the kernel binds the schedule then.
        $app->make(\Illuminate\Contracts\Console\Kernel::class);
    }

    public function tearDown(): void
    {
        if (is_file($this->lockPath)) {
            unlink($this->lockPath);
        }

        parent::tearDown();
    }

    /** @test */
    public function the_lockfile_is_sent_after_package_discover_with_a_short_timeout()
    {
        $this->bindClient([new Response(202, [], '{"queued":true}')]);

        $this->finishCommand('package:discover');

        $this->assertSame(['cve_scan'], $this->sentTypes());

        $sent = $this->sent(0);

        $this->assertSame(['laravel/framework' => 'v12.0.1'], $sent['composer_lock']['packages']);
        $this->assertSame(5.0, (float) $this->history[0]['options']['timeout']);
        $this->assertSame(2.0, (float) $this->history[0]['options']['connect_timeout']);
    }

    /** @test */
    public function nothing_is_sent_after_other_commands()
    {
        $this->bindClient([new Response(202)]);

        $this->finishCommand('migrate');

        $this->assertSame([], $this->sentTypes());
    }

    /** @test */
    public function nothing_is_sent_after_package_discover_without_keys()
    {
        $this->bindClient([new Response(202)], new Client('', ''));

        $this->finishCommand('package:discover');

        $this->assertSame([], $this->sentTypes());
    }

    /** @test */
    public function nothing_is_sent_after_package_discover_when_cve_scanning_is_off_or_left_to_the_scheduler()
    {
        $this->bindClient([new Response(202), new Response(202)]);

        $this->app['config']['larabug.cve.enabled'] = false;
        $this->finishCommand('package:discover');

        $this->app['config']['larabug.cve.enabled'] = true;
        $this->app['config']['larabug.cve.trigger'] = 'schedule';
        $this->finishCommand('package:discover');

        $this->assertSame([], $this->sentTypes());
    }

    /** @test */
    public function nothing_is_sent_without_a_lockfile()
    {
        $this->bindClient([new Response(202)]);

        unlink($this->lockPath);

        $this->finishCommand('package:discover');

        $this->assertSame([], $this->sentTypes());
    }

    /** @test */
    public function a_failing_send_never_fails_the_install()
    {
        $this->bindClient([
            new ConnectException('timed out', new GuzzleRequest('POST', 'https://www.larabug.com/api/log')),
        ]);

        $this->finishCommand('package:discover');

        $this->bindClient([new Exception('boom')]);

        $this->finishCommand('package:discover');

        $this->assertSame(['cve_scan', 'cve_scan'], $this->sentTypes());
    }

    /** @test */
    public function the_lockfile_is_sent_when_larabug_asks_for_it()
    {
        $client = $this->client([
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{"id":"1"}'),
            new Response(202, [], '{"queued":true}'),
        ]);

        (new LaraBug($client))->handle(new Exception('Order 1 not found'));

        $this->assertSame([null, 'cve_scan'], $this->sentTypes());
        $this->assertSame(5.0, (float) $this->history[1]['options']['timeout']);
    }

    /** @test */
    public function the_ask_is_taken_up_once_per_process()
    {
        $wanted = ['X-LaraBug-Lockfile-Wanted' => 'composer'];

        $client = $this->client([
            new Response(200, $wanted, '{"id":"1"}'),
            // The lockfile's own response asking again does not loop.
            new Response(202, $wanted, '{"queued":true}'),
            new Response(200, $wanted, '{"id":"2"}'),
        ]);

        $larabug = new LaraBug($client);
        $larabug->handle(new Exception('Order 1 not found'));
        $larabug->handle(new Exception('Order 2 not found'));

        $this->assertSame([null, 'cve_scan', null], $this->sentTypes());
    }

    /** @test */
    public function only_an_ask_for_the_composer_lockfile_is_taken_up()
    {
        $client = $this->client([
            new Response(200, [], '{"id":"1"}'),
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'npm'], '{"id":"2"}'),
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => ' NPM , Composer '], '{"id":"3"}'),
            new Response(202),
        ]);

        $larabug = new LaraBug($client);

        foreach ([1, 2, 3] as $i) {
            $larabug->handle(new Exception("Order {$i} not found"));
        }

        $this->assertSame([null, null, null, 'cve_scan'], $this->sentTypes());
    }

    /** @test */
    public function the_ask_is_ignored_without_the_request_trigger()
    {
        $this->app['config']['larabug.cve.trigger'] = 'schedule';

        $client = $this->client([new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{"id":"1"}')]);

        (new LaraBug($client))->handle(new Exception('Order 1 not found'));

        $this->assertSame([null], $this->sentTypes());
    }

    /** @test */
    public function the_scan_commands_own_response_is_not_taken_as_an_ask()
    {
        $this->bindClient([new Response(202, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{"queued":true}')]);

        $this->artisan('larabug:scan')->assertExitCode(0);

        $this->assertSame(['cve_scan'], $this->sentTypes());
    }

    /**
     * On a web request (and under Octane) the lockfile goes once the response
     * is out, never while the request is being handled.
     *
     * @test
     */
    public function on_a_web_request_the_lockfile_is_sent_after_the_response()
    {
        $this->app->instance(LockfileSender::class, new class($this->app->make(\LaraBug\Scanners\ComposerLockScanner::class)) extends LockfileSender {
            protected function canWaitForResponse(): bool
            {
                return true;
            }
        });

        $client = $this->client([
            new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'composer'], '{"id":"1"}'),
            new Response(202),
        ]);

        (new LaraBug($client))->handle(new Exception('Order 1 not found'));

        $this->assertSame([null], $this->sentTypes());

        $this->app->terminate();

        $this->assertSame([null, 'cve_scan'], $this->sentTypes());
    }

    /** @test */
    public function the_scheduler_runs_the_scan_for_the_schedule_and_both_triggers_only()
    {
        foreach (['both' => 1, 'schedule' => 1, 'request' => 0] as $trigger => $expected) {
            $this->trigger = $trigger;
            $this->refreshApplication();

            $this->assertCount($expected, $this->scheduledScans(), "trigger {$trigger}");
        }
    }

    protected function scheduledScans(): array
    {
        return array_values(array_filter($this->app->make(Schedule::class)->events(), function (Event $event) {
            return strpos((string) $event->command, 'larabug:scan') !== false;
        }));
    }

    protected function client(array $responses, ?Client $client = null): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        $client = $client ?: new Client('login', 'project');
        $client->setGuzzleHttpClient(new \GuzzleHttp\Client(['handler' => $stack]));

        return $client;
    }

    protected function bindClient(array $responses, ?Client $client = null): Client
    {
        $client = $this->client($responses, $client);

        $this->app->instance(Client::class, $client);

        return $client;
    }

    protected function finishCommand(string $command): void
    {
        event(new CommandFinished($command, new ArrayInput([]), new NullOutput(), 0));
    }

    /**
     * The type of every request sent, null for an exception report.
     */
    protected function sentTypes(): array
    {
        return array_map(function ($transaction) {
            return json_decode((string) $transaction['request']->getBody(), true)['type'] ?? null;
        }, $this->history);
    }

    protected function sent(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }
}
