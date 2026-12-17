<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use LaraBug\Http\AskedSends;
use GuzzleHttp\Psr7\Response;
use LaraBug\Cve\InstalledPackages;
use Illuminate\Queue\Events\Looping;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;

/**
 * The vulnerability scan without a schedule: every send carries a fingerprint
 * of the installed packages, and the list goes out once when the server asks.
 */
class InstalledPackagesTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface}> */
    protected array $sent = [];

    /** @var array<int, Response> */
    protected array $answers = [];

    public function setUp(): void
    {
        parent::setUp();

        config([
            'larabug.server' => 'https://larabug.test/api/log',
            'larabug.compression.enabled' => false,
            'larabug.retry_buffer.enabled' => false,
        ]);

        $stack = HandlerStack::create(function () {
            return \GuzzleHttp\Promise\Create::promiseFor(array_shift($this->answers) ?? new Response(200, [], '{}'));
        });
        $stack->push(Middleware::history($this->sent));

        $this->app->make(Client::class)->setGuzzleHttpClient(new GuzzleClient(['handler' => $stack]));
    }

    #[Test]
    public function the_list_is_what_composer_installed_without_the_root_or_dev_packages()
    {
        $packages = InstalledPackages::packages();

        $this->assertArrayHasKey('laravel/framework', $packages);
        $this->assertArrayHasKey('guzzlehttp/guzzle', $packages);
        $this->assertArrayNotHasKey('larabug/larabug', $packages);
        $this->assertArrayNotHasKey('phpunit/phpunit', $packages);
        $this->assertSame(array_keys($packages), collect($packages)->keys()->sort()->values()->all());
    }

    #[Test]
    public function dev_packages_are_in_it_when_asked_for()
    {
        config(['larabug.cve.include_dev' => true]);

        $this->assertArrayHasKey('phpunit/phpunit', InstalledPackages::packages());
    }

    #[Test]
    public function every_send_carries_the_fingerprint()
    {
        $this->app->make(Client::class)->reportRequests([['path' => '/']]);

        $fingerprint = $this->sent[0]['request']->getHeaderLine('X-LaraBug-Packages');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $fingerprint);
        $this->assertSame(InstalledPackages::fingerprint(), $fingerprint);
    }

    #[Test]
    public function nothing_is_sent_about_packages_with_scanning_off()
    {
        config(['larabug.cve.enabled' => false]);

        $this->answers[] = new Response(200, ['X-LaraBug-Send-Packages' => '1'], '{}');

        $this->app->make(Client::class)->reportRequests([['path' => '/']]);
        $this->app->terminate();

        $this->assertCount(1, $this->sent);
        $this->assertFalse($this->sent[0]['request']->hasHeader('X-LaraBug-Packages'));
    }

    #[Test]
    public function the_list_goes_out_once_after_the_request_when_the_server_asks()
    {
        $this->answers[] = new Response(200, ['X-LaraBug-Send-Packages' => '1'], '{}');
        $this->answers[] = new Response(200, ['X-LaraBug-Send-Packages' => '1'], '{}');

        $client = $this->app->make(Client::class);
        $client->reportRequests([['path' => '/']]);
        $client->reportRequests([['path' => '/']]);

        // Not during the request: only the two sends so far.
        $this->assertCount(2, $this->sent);

        $this->app->terminate();
        $this->app->terminate();

        $this->assertCount(3, $this->sent);

        $scan = json_decode((string) $this->sent[2]['request']->getBody(), true);

        $this->assertSame('cve_scan', $scan['type']);
        $this->assertSame('project-key', $scan['project']);
        $this->assertSame(InstalledPackages::fingerprint(), $scan['composer_lock']['content_hash']);
        $this->assertSame(InstalledPackages::packages(), $scan['composer_lock']['packages']);
        $this->assertSame('laravel', $scan['composer_lock']['framework']);
        $this->assertSame('installed', $scan['composer_lock']['source']);
    }

    #[Test]
    public function a_worker_sends_the_list_between_two_jobs()
    {
        $this->answers[] = new Response(200, ['X-LaraBug-Send-Packages' => '1'], '{}');

        $this->app->make(Client::class)->reportRequests([['path' => '/']]);

        $this->app['events']->dispatch(new Looping('redis', 'default'));

        $this->assertCount(2, $this->sent);
        $this->assertSame('cve_scan', json_decode((string) $this->sent[1]['request']->getBody(), true)['type']);
    }

    #[Test]
    public function nothing_more_is_sent_when_the_server_does_not_ask()
    {
        $this->app->make(Client::class)->reportRequests([['path' => '/']]);
        $this->app->terminate();

        $this->assertCount(1, $this->sent);
        $this->assertFalse(AskedSends::hasPending());
    }
}
