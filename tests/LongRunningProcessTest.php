<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use Illuminate\Http\Request;
use LaraBug\Requests\Sampler;
use Illuminate\Queue\Jobs\SyncJob;
use LaraBug\Requests\TraceContext;
use LaraBug\Requests\RequestBuffer;
use LaraBug\Requests\RequestMonitor;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Queue\Events\JobProcessing;
use LaraBug\Http\Middleware\CaptureRequest;
use Illuminate\Http\Response as HttpResponse;

/**
 * An Octane worker serves request after request, and a queue worker runs job
 * after job, in one process. What one of them left behind must not end up on
 * the next one's record or report.
 */
class LongRunningProcessTest extends TestCase
{
    protected function tearDown(): void
    {
        LaraBug::clearContext();

        parent::tearDown();
    }

    #[Test]
    public function a_second_request_on_the_same_monitor_starts_from_a_clean_record()
    {
        $monitor = new RequestMonitor();
        $flushes = 0;
        $monitor->beforeFlush(function () use (&$flushes) {
            $flushes++;
        });

        $first = $this->serve($monitor, function () use ($monitor) {
            $monitor->recordQuery('select * from orders', 'mysql', 1.5);
            $monitor->setRoute(['path' => '/orders', 'name' => 'orders.index']);
            $monitor->recordException('first-exception');
        });

        $second = $this->serve($monitor, fn () => null);

        $this->assertSame(1, $first['queries']);
        $this->assertSame('/orders', $first['route_path']);
        $this->assertSame('first-exception', $first['exception_id']);

        $this->assertSame(0, $second['queries']);
        $this->assertSame([], $second['sql']);
        $this->assertSame('', $second['route_path']);
        $this->assertSame('', $second['exception_id']);
        $this->assertSame(0, $second['exceptions']);

        // Registered once per process, so it runs for every request.
        $this->assertSame(2, $flushes);
    }

    #[Test]
    public function an_octane_request_starts_from_a_clean_record_context_and_trace()
    {
        $monitor = $this->app->make(RequestMonitor::class);
        $monitor->recordQuery('select 1', 'mysql', 1.0);
        LaraBug::context(['order' => 1]);
        $trace = TraceContext::id();

        $this->app['events']->dispatch('Laravel\Octane\Events\RequestReceived');

        $record = $this->serve($monitor, fn () => null);

        $this->assertSame(0, $record['queries']);
        $this->assertNotSame($trace, TraceContext::id());
        $this->assertArrayNotHasKey('custom_data', $this->reportedException());
    }

    #[Test]
    public function a_worker_forgets_the_context_the_previous_job_set()
    {
        LaraBug::context(['order' => 1]);

        $this->app['events']->dispatch(new JobProcessing('redis', $this->job()));

        $this->assertArrayNotHasKey('custom_data', $this->reportedException());
    }

    #[Test]
    public function a_job_on_the_sync_queue_keeps_the_context_of_the_execution_that_dispatched_it()
    {
        LaraBug::context(['order' => 1]);

        $this->app['events']->dispatch(new JobProcessing('sync', $this->job()));

        $this->assertSame(['order' => 1], $this->reportedException()['custom_data']);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportedException(): array
    {
        config(['larabug.environments' => ['testing'], 'larabug.sleep' => 0]);

        $client = new LaraBugClient('login-key', 'project-key');

        (new LaraBug($client))->handle(new Exception('reported'));

        return $client->requests()[0]['exception'];
    }

    /**
     * @return array<string, mixed>
     */
    private function serve(RequestMonitor $monitor, callable $during): array
    {
        config(['larabug.requests.sample_rate' => 1.0]);

        $buffer = new class () extends RequestBuffer {
            /** @var array<int, array<string, mixed>> */
            public array $records = [];

            public function __construct()
            {
            }

            public function add(array $record): void
            {
                $this->records[] = $record;
            }
        };

        $middleware = new CaptureRequest($monitor, new Sampler(), $buffer);

        $request = Request::create('/orders', 'GET');
        $response = new HttpResponse('ok', 200);

        $middleware->handle($request, function () use ($during, $response) {
            $during();

            return $response;
        });
        $middleware->terminate($request, $response);

        return $buffer->records[0];
    }

    private function job(): SyncJob
    {
        return new SyncJob($this->app, '{"job":"Illuminate\\\\Queue\\\\CallQueuedHandler@call","data":{}}', 'redis', 'default');
    }
}
