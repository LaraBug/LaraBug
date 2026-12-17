<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use Throwable;
use LogicException;
use LaraBug\LaraBug;
use RuntimeException;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;

class ReportFilterTest extends TestCase
{
    protected LaraBugClient $client;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.sleep', 0);
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->client = new LaraBugClient('login-key', 'project-key');
    }

    #[Test]
    public function a_filter_can_change_the_report()
    {
        LaraBug::filterReportsUsing(function (array $report, Throwable $exception) {
            $report['exception'] = str_replace('4111111111111111', '[card]', $report['exception']);

            return $report;
        });

        $this->report(new RuntimeException('Card 4111111111111111 was declined'));

        $this->client->assertRequestsSent(1);
        $this->assertSame('Card [card] was declined', $this->client->requests()[0]['exception']['exception']);
    }

    #[Test]
    public function a_filter_returning_null_drops_the_report()
    {
        LaraBug::filterReportsUsing(fn (array $report, Throwable $exception) => $exception instanceof LogicException ? null : $report);

        $this->report(new LogicException('Expected'));
        $this->report(new RuntimeException('Unexpected'));

        $this->client->assertRequestsSent(1);
        $this->assertSame(RuntimeException::class, $this->client->requests()[0]['exception']['class']);
    }

    #[Test]
    public function a_filter_that_throws_sends_nothing_and_breaks_nothing()
    {
        LaraBug::filterReportsUsing(fn () => throw new RuntimeException('Broken filter'));

        $this->assertFalse($this->report(new RuntimeException('Checkout failed')));

        $this->client->assertRequestsSent(0);
    }

    #[Test]
    public function a_repeat_held_back_by_the_sleep_window_is_sent_filtered()
    {
        config(['larabug.sleep' => 60]);

        LaraBug::filterReportsUsing(function (array $report) {
            $report['exception'] = str_replace('secret', '[removed]', $report['exception']);

            return $report;
        });

        $laraBug = new LaraBug($this->client);
        $exception = new RuntimeException('A secret leaked');

        $laraBug->handle($exception);
        $laraBug->handle($exception);
        $laraBug->flushHeldBackRepeats();

        $this->client->assertRequestsSent(2);
        $this->assertSame('A [removed] leaked', $this->client->requests()[1]['exception']['exception']);
        $this->assertSame(1, $this->client->requests()[1]['exception']['repeats']);
    }

    #[Test]
    public function removing_the_filter_sends_reports_as_they_are()
    {
        LaraBug::filterReportsUsing(fn () => null);
        LaraBug::filterReportsUsing(null);

        $this->report(new RuntimeException('Checkout failed'));

        $this->client->assertRequestsSent(1);
    }

    private function report(Throwable $exception): mixed
    {
        return (new LaraBug($this->client))->handle($exception);
    }
}
