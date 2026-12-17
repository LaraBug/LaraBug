<?php

namespace LaraBug\Tests;

use Error;
use Exception;
use LaraBug\LaraBug;
use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use LaraBug\Http\AskedSends;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Handler\MockHandler;
use LaraBug\Scanners\NpmLockScanner;
use Illuminate\Filesystem\Filesystem;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Events\CommandFinished;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class LockfileScanTest extends TestCase
{
    protected string $directory;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $sent = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/larabug-lockfile-scan-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0775, true);

        file_put_contents("{$this->directory}/composer.lock", json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v12.0.1']],
        ]));

        copy(__DIR__.'/Fixtures/npm/package-lock-v3/package-lock.json', "{$this->directory}/package-lock.json");

        $this->app->instance(NpmLockScanner::class, new NpmLockScanner($this->directory));

        config([
            'larabug.server' => 'https://larabug.test/api/log',
            'larabug.cve.enabled' => true,
            'larabug.cve.trigger' => 'both',
            'larabug.cve.npm' => true,
            'larabug.cve.lock_path' => "{$this->directory}/composer.lock",
        ]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function an_install_sends_the_lockfiles()
    {
        $this->app->instance(Client::class, $this->client([new Response(202, [], '{"queued":true}')]));

        $this->discover();

        $this->assertCount(1, $this->sent);

        $scan = $this->payload(0);

        $this->assertSame('cve_scan', $scan['type']);
        $this->assertSame('project-key', $scan['project']);
        $this->assertArrayHasKey('laravel/framework', $scan['composer_lock']['packages']);
        $this->assertSame('package-lock.json', $scan['npm_lock']['lockfile']);
    }

    #[Test]
    public function an_install_without_keys_sends_nothing()
    {
        $this->app->instance(Client::class, $this->client([], login: ''));

        $this->discover();

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function an_install_without_a_network_carries_on()
    {
        $this->app->instance(Client::class, $this->client([
            new ConnectException('cURL error 6', new Request('POST', 'https://larabug.test/api/log')),
        ]));

        $this->discover();

        $this->assertCount(1, $this->sent);
    }

    #[Test]
    public function an_install_sends_nothing_when_only_the_schedule_triggers()
    {
        config(['larabug.cve.trigger' => 'schedule']);

        $this->app->instance(Client::class, $this->client([]));

        $this->discover();

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function an_install_sends_nothing_when_scanning_is_off()
    {
        config(['larabug.cve.enabled' => false]);

        $this->app->instance(Client::class, $this->client([]));

        $this->discover();

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function an_answer_asking_for_the_lockfiles_has_them_sent_once_per_process()
    {
        $client = $this->client([
            $this->wanting('composer, npm'),
            new Response(202, [], '{"queued":true}'),
            $this->wanting('composer,npm'),
        ]);

        $client->reportCommands([['command' => 'inspire']]);
        $this->app->terminate();
        $client->reportCommands([['command' => 'inspire']]);
        $this->app->terminate();

        $this->assertSame(['commands_batch', 'cve_scan', 'commands_batch'], $this->types());
        $this->assertArrayHasKey('composer_lock', $this->payload(1));
        $this->assertArrayHasKey('npm_lock', $this->payload(1));
    }

    #[Test]
    public function only_the_lockfiles_named_are_sent()
    {
        $client = $this->client([$this->wanting('npm, yarn-berry'), new Response(202)]);

        $client->reportCommands([['command' => 'inspire']]);
        $this->app->terminate();

        $this->assertSame(['commands_batch', 'cve_scan'], $this->types());
        $this->assertArrayNotHasKey('composer_lock', $this->payload(1));
        $this->assertArrayHasKey('npm_lock', $this->payload(1));
    }

    #[Test]
    public function an_answer_that_asks_for_nothing_sends_nothing_more()
    {
        $client = $this->client([new Response(200), new Response(200, ['X-LaraBug-Lockfile-Wanted' => 'gemfile'])]);

        $client->reportCommands([['command' => 'inspire']]);
        $client->reportCommands([['command' => 'inspire']]);

        $this->assertSame(['commands_batch', 'commands_batch'], $this->types());
    }

    #[Test]
    public function the_server_is_not_answered_when_only_the_schedule_triggers()
    {
        config(['larabug.cve.trigger' => 'schedule']);

        $this->client([$this->wanting('composer')])->reportCommands([['command' => 'inspire']]);

        $this->assertSame(['commands_batch'], $this->types());
    }

    #[Test]
    public function a_web_request_sends_them_after_the_response_and_never_during_it()
    {
        $this->servingAWebRequest();

        $client = $this->client([$this->wanting('composer'), new Response(200), new Response(202)]);

        config(['larabug.environments' => ['testing']]);

        (new LaraBug($client))->handle(new Exception('During the request'));
        $client->reportCommands([['command' => 'still serving']]);

        $this->assertSame(['exception', 'commands_batch'], $this->types());

        $this->app->terminate();

        $this->assertSame(['exception', 'commands_batch', 'cve_scan'], $this->types());

        $this->app->terminate();

        $this->assertCount(3, $this->sent);
    }

    #[Test]
    public function a_command_sends_them_once_it_has_ended_and_not_while_it_runs()
    {
        $client = $this->client([$this->wanting('composer'), new Response(202)]);

        $client->reportCommands([['command' => 'still running']]);

        $this->assertSame(['commands_batch'], $this->types());

        $this->app->terminate();

        $this->assertSame(['commands_batch', 'cve_scan'], $this->types());
    }

    #[Test]
    public function an_answer_that_arrives_after_terminating_is_sent_when_the_process_ends()
    {
        $this->servingAWebRequest();

        $client = $this->client([$this->wanting('composer'), new Response(202)]);

        $this->app->terminating(fn () => $client->reportCommands([['command' => 'flushed at the end']]));

        $this->app->terminate();

        $this->assertSame(['commands_batch'], $this->types());

        AskedSends::sendPending();

        $this->assertSame(['commands_batch', 'cve_scan'], $this->types());
    }

    #[Test]
    public function an_error_while_sending_never_reaches_the_application()
    {
        $client = new Client('login-key', 'project-key', new GuzzleClient(['handler' => function () {
            throw new Error('Something in the client broke');
        }]));

        $this->assertNull($client->reportCommands([['command' => 'inspire']]));
        $this->assertNull($client->report(['exception' => 'Boom']));
    }

    #[Test]
    public function checking_for_a_repeated_exception_never_throws()
    {
        config(['larabug.sleep' => 60]);

        $laraBug = new LaraBug($this->client([]));

        $this->assertFalse($laraBug->isSleepingException([]));
        $this->assertFalse($laraBug->isSleepingException(['host' => ['not', 'a', 'string'], 'line' => new \stdClass()]));
        $this->assertTrue($laraBug->addExceptionToSleep(['host' => null]));
        $this->assertTrue($laraBug->isSleepingException(['host' => null]));
    }

    protected function discover(): void
    {
        $this->app['events']->dispatch(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput(), 0));
    }

    protected function servingAWebRequest(): void
    {
        \Closure::bind(fn () => $this->isRunningInConsole = false, $this->app, $this->app::class)();
    }

    protected function wanting(string $lockfiles): Response
    {
        return new Response(200, ['X-LaraBug-Lockfile-Wanted' => $lockfiles], '{}');
    }

    /**
     * @param  array<int, mixed>  $answers
     */
    protected function client(array $answers, string $login = 'login-key'): Client
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return new Client($login, 'project-key', new GuzzleClient(['handler' => $stack]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(int $index): array
    {
        $body = (string) $this->sent[$index]['request']->getBody();

        return json_decode($this->sent[$index]['request']->getHeaderLine('Content-Encoding') === 'gzip' ? gzdecode($body) : $body, true);
    }

    /**
     * @return array<int, string>
     */
    protected function types(): array
    {
        return array_map(
            fn (int $index) => $this->payload($index)['type'] ?? 'exception',
            array_keys($this->sent)
        );
    }
}
