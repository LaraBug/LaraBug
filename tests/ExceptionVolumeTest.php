<?php

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use RuntimeException;
use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Handler\MockHandler;
use Illuminate\Queue\Events\Looping;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Contracts\Debug\ExceptionHandler;

/**
 * Repeats of an exception rolled up into one report, and the exception
 * handler's reports sampled, all in memory.
 */
class ExceptionVolumeTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $sent = [];

    protected Client $client;

    public function setUp(): void
    {
        parent::setUp();

        config([
            'larabug.environments' => ['testing'],
            'larabug.server' => 'https://larabug.test/api/log',
            'larabug.sleep' => 60,
        ]);

        $stack = HandlerStack::create(new MockHandler(array_fill(0, 200, new Response(200, [], '{}'))));
        $stack->push(Middleware::history($this->sent));

        $this->client = new Client('login-key', 'project-key', new GuzzleClient(['handler' => $stack]));

        $this->app->instance('larabug', new LaraBug($this->client));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['LARAVEL_OCTANE']);
        \Carbon\Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_first_occurrence_is_sent_at_once_without_a_repeats_count()
    {
        $this->laraBug()->handle(new Exception('Once'));

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('repeats', $this->exception(0));
        $this->assertArrayNotHasKey('sample_rate', $this->exception(0));
    }

    #[Test]
    public function repeats_within_the_window_ride_on_the_next_report_of_the_exception()
    {
        $exception = new Exception('Again and again');

        foreach (range(1, 5) as $occurrence) {
            $this->laraBug()->handle($exception);
        }

        $this->assertCount(1, $this->sent);

        $this->travel(61)->seconds();

        $this->laraBug()->handle($exception);

        $this->assertCount(2, $this->sent);
        $this->assertSame(5, $this->exception(1)['repeats']);
    }

    #[Test]
    public function repeats_are_kept_apart_per_exception()
    {
        $first = new Exception('First');
        $second = new RuntimeException('Second');

        foreach (range(1, 3) as $occurrence) {
            $this->laraBug()->handle($first);
            $this->laraBug()->handle($second);
        }

        $this->app->terminate();

        $this->assertSame([null, null, 2, 2], array_map(fn (int $i) => $this->exception($i)['repeats'] ?? null, range(0, 3)));
        $this->assertSame(['First', 'Second', 'First', 'Second'], array_map(fn (int $i) => $this->exception($i)['exception'], range(0, 3)));
    }

    #[Test]
    public function the_end_of_a_request_sends_what_was_held_back()
    {
        $exception = new Exception('Held back');

        \Carbon\Carbon::setTestNow('2026-12-17 10:00:00');
        $this->laraBug()->handle($exception);

        \Carbon\Carbon::setTestNow('2026-12-17 10:00:05');
        $this->laraBug()->handle($exception);
        $this->laraBug()->handle($exception);

        $this->app->terminate();

        $this->assertCount(2, $this->sent);
        $this->assertSame(2, $this->exception(1)['repeats']);
        $this->assertStringStartsWith('2026-12-17T10:00:05', $this->payload(1)['occurred_at']);

        $this->app->terminate();

        $this->assertCount(2, $this->sent);
    }

    #[Test]
    public function under_octane_a_request_end_keeps_rolling_up_until_the_window_passes()
    {
        $_SERVER['LARAVEL_OCTANE'] = 1;

        $exception = new Exception('Across requests');

        $this->laraBug()->handle($exception);
        $this->laraBug()->handle($exception);
        $this->app->terminate();

        $this->laraBug()->handle($exception);
        $this->app->terminate();

        $this->assertCount(1, $this->sent);

        $this->travel(61)->seconds();
        $this->app->terminate();

        $this->assertCount(2, $this->sent);
        $this->assertSame(2, $this->exception(1)['repeats']);
    }

    #[Test]
    public function a_queue_worker_sends_repeats_once_their_window_has_passed_and_everything_when_it_stops()
    {
        $first = new Exception('Worker first');
        $second = new Exception('Worker second');

        $this->laraBug()->handle($first);
        $this->laraBug()->handle($first);

        $this->travel(30)->seconds();

        $this->laraBug()->handle($second);
        $this->laraBug()->handle($second);

        event(new Looping('redis', 'default'));
        $this->assertCount(2, $this->sent);

        $this->travel(31)->seconds();

        event(new Looping('redis', 'default'));
        $this->assertCount(3, $this->sent);
        $this->assertSame('Worker first', $this->exception(2)['exception']);

        event(new WorkerStopping());
        $this->assertCount(4, $this->sent);
        $this->assertSame('Worker second', $this->exception(3)['exception']);
        $this->assertSame(1, $this->exception(3)['repeats']);
    }

    #[Test]
    public function only_so_many_held_back_reports_are_kept_whole()
    {
        $exceptions = array_map(fn (int $number) => new Exception("Distinct {$number}"), range(1, 51));

        foreach ($exceptions as $exception) {
            $this->laraBug()->handle($exception);
            $this->laraBug()->handle($exception);
        }

        $this->app->terminate();

        $this->assertCount(51 + 50, $this->sent);
    }

    #[Test]
    public function a_count_that_could_not_be_kept_whole_still_rides_on_the_next_report()
    {
        $exceptions = array_map(fn (int $number) => new Exception("Distinct {$number}"), range(1, 51));

        foreach ($exceptions as $exception) {
            $this->laraBug()->handle($exception);
            $this->laraBug()->handle($exception);
            $this->laraBug()->handle($exception);
        }

        $this->travel(61)->seconds();

        $this->laraBug()->handle($exceptions[50]);

        $this->assertSame(3, $this->exception(count($this->sent) - 1)['repeats']);
    }

    #[Test]
    public function the_exception_handler_is_sampled_and_says_at_what_rate()
    {
        config(['larabug.exceptions.sample_rate' => 0.5]);

        mt_srand(42);

        foreach (range(1, 40) as $number) {
            $this->app[ExceptionHandler::class]->report(new Exception("Sampled {$number}"));
        }

        $this->assertGreaterThan(5, count($this->sent));
        $this->assertLessThan(35, count($this->sent));

        foreach (array_keys($this->sent) as $index) {
            $this->assertSame(0.5, $this->exception($index)['sample_rate']);
        }
    }

    #[Test]
    public function a_sample_rate_of_zero_sends_nothing_the_handler_reports()
    {
        config(['larabug.exceptions.sample_rate' => 0]);

        $this->app[ExceptionHandler::class]->report(new Exception('Sampled out'));

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function an_exception_the_application_reports_itself_is_never_sampled_out()
    {
        config(['larabug.exceptions.sample_rate' => 0]);

        $this->laraBug()->handle(new Exception('Reported on purpose'));

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('sample_rate', $this->exception(0));
    }

    #[Test]
    public function a_full_sample_rate_adds_no_field()
    {
        $this->app[ExceptionHandler::class]->report(new Exception('Every one'));

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('sample_rate', $this->exception(0));
    }

    #[Test]
    public function repeats_held_back_from_a_sampled_report_keep_its_rate()
    {
        config(['larabug.exceptions.sample_rate' => 0.999999]);

        $exception = new Exception('Sampled and repeated');

        $this->laraBug()->handleReported($exception);
        $this->laraBug()->handleReported($exception);

        $this->app->terminate();

        $this->assertCount(2, $this->sent);
        $this->assertSame(1, $this->exception(1)['repeats']);
        $this->assertSame(0.999999, $this->exception(1)['sample_rate']);
    }

    #[Test]
    public function a_browser_error_rolls_up_too()
    {
        foreach (range(1, 3) as $occurrence) {
            $this->laraBug()->handle(new \ErrorException('undefined is not a function'), 'javascript', [
                'file' => 'https://app.test/js/app.js',
                'line' => 12,
                'message' => 'undefined is not a function',
                'stack' => 'at app.js:12',
                'url' => 'https://app.test/orders',
            ]);
        }

        $this->assertCount(1, $this->sent);

        $this->app->terminate();

        $this->assertCount(2, $this->sent);
        $this->assertSame(2, $this->exception(1)['repeats']);
        $this->assertSame('https://app.test/js/app.js', $this->exception(1)['file']);
    }

    #[Test]
    public function each_request_sends_the_repeats_it_held_back_when_it_ends()
    {
        foreach (range(1, 3) as $request) {
            $this->postJson('/larabug-api/javascript-report', [
                'message' => 'undefined is not a function',
                'file' => 'https://app.test/js/app.js',
                'line' => 12,
                'stack' => 'at app.js:12',
                'url' => 'https://app.test/orders',
            ])->assertOk();
        }

        $this->assertSame([null, 1, 1], array_map(fn (int $i) => $this->exception($i)['repeats'] ?? null, range(0, 2)));
    }

    protected function laraBug(): LaraBug
    {
        return $this->app['larabug'];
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
     * @return array<string, mixed>
     */
    protected function exception(int $index): array
    {
        return $this->payload($index)['exception'];
    }
}
