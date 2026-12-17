<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use LaraBug\Requests\Sampler;
use LaraBug\Queue\EventBuffer;
use LaraBug\Queue\LoadMonitor;
use LaraBug\Queue\JobDataCollector;
use LaraBug\Requests\RequestMonitor;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;

/**
 * A setting read from .env arrives as a string, "50" rather than 50. The
 * source runs with strict types, where a string handed to an int is an error
 * rather than a conversion, so every number read from the config is cast.
 */
class ConfigFromEnvironmentTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.sleep', '0');
        $app['config']->set('larabug.lines_count', '12');
        $app['config']->set('larabug.frame_lines_count', '5');
        $app['config']->set('larabug.max_code_frames', '20');
        $app['config']->set('larabug.jobs.batch_size', '50');
        $app['config']->set('larabug.jobs.flush_interval', '30');
        $app['config']->set('larabug.jobs.max_payload_size', '10000');
        $app['config']->set('larabug.jobs.auto_batch_threshold', '10');
        $app['config']->set('larabug.jobs.auto_batch_disable_threshold', '5');
        $app['config']->set('larabug.jobs.auto_batch_cooldown', '5');
        $app['config']->set('larabug.requests.sample_rate', '0.5');
        $app['config']->set('larabug.requests.max_queries', '100');
    }

    #[Test]
    public function an_exception_is_reported_with_numbers_set_as_strings()
    {
        $client = new LaraBugClient('login-key', 'project-key');

        (new LaraBug($client))->handle(new Exception('Read from .env'));

        $client->assertRequestsSent(1);
        $this->assertNotEmpty($client->requests()[0]['exception']['executor']);
    }

    #[Test]
    public function the_job_and_request_monitors_build_with_numbers_set_as_strings()
    {
        $this->assertCount(0, new EventBuffer(new LaraBugClient('login-key', 'project-key'), config('larabug')));
        $this->assertSame(0, (new LoadMonitor())->getCurrentRate());
        $this->assertInstanceOf(JobDataCollector::class, new JobDataCollector(config('larabug')));
        $this->assertSame(0.5, (new Sampler())->rate());
        $this->assertFalse((new RequestMonitor())->started());
    }
}
