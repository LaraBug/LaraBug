<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use LaraBug\Logger\LogBuffer;
use LaraBug\Support\Credentials;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Console\Events\CommandStarting;

/**
 * An application that installed the package but has no keys (a local
 * checkout, a CI run) has nothing to send with: every send would be refused.
 * So nothing is collected and nothing is sent.
 */
class WithoutKeysTest extends TestCase
{
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('larabug.login_key', '');
        $app['config']->set('larabug.project_key', '');
        $app['config']->set('larabug.environments', ['testing']);
    }

    #[Test]
    public function nothing_listens_to_the_application()
    {
        $this->assertSame([], $this->ourListeners(CommandStarting::class));
        $this->assertSame([], $this->ourListeners(JobProcessing::class));
    }

    #[Test]
    public function the_log_channel_is_not_added_to_the_applications_stack()
    {
        $this->assertNotSame('larabug-stack', config('logging.default'));
        $this->assertNotContains('larabug-logs', (array) config('logging.channels.'.config('logging.default').'.channels'));

        // Still defined, so a stack that names it keeps resolving.
        $this->assertSame('larabug-logs', config('logging.channels.larabug-logs.driver'));
    }

    #[Test]
    public function a_log_buffer_built_anyway_collects_nothing()
    {
        $this->assertFalse($this->app->make(LogBuffer::class)->enabled());
    }

    #[Test]
    public function an_exception_is_not_sent()
    {
        $client = new LaraBugClient('', '');

        $this->assertFalse((new LaraBug($client))->handle(new Exception('no keys')));

        $client->assertRequestsSent(0);
    }

    #[Test]
    public function a_dsn_counts_as_keys()
    {
        config(['larabug.dsn' => 'https://login:project@larabug.test/api/log']);

        $credentials = Credentials::fromConfig($this->app['config']);

        $this->assertTrue($credentials->isComplete());
        $this->assertSame('login', $credentials->loginKey);
        $this->assertSame('project', $credentials->projectKey);
        $this->assertSame('https://larabug.test/api/log', $credentials->server);
    }

    #[Test]
    public function one_key_alone_is_not_enough()
    {
        config(['larabug.login_key' => 'login-key']);

        $this->assertFalse(Credentials::fromConfig($this->app['config'])->isComplete());

        config(['larabug.login_key' => null, 'larabug.project_key' => 'project-key']);

        $this->assertFalse(Credentials::fromConfig($this->app['config'])->isComplete());
    }
}
