<?php

namespace LaraBug\Tests;

use Exception;
use Throwable;
use ErrorException;
use LaraBug\LaraBug;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use LaraBug\Concerns\Fingerprintable;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Database\QueryException;

class ExceptionGroupingTest extends TestCase
{
    protected LaraBug $laraBug;

    protected LaraBugClient $client;

    public function setUp(): void
    {
        parent::setUp();

        config(['larabug.environments' => ['testing'], 'larabug.sleep' => 0]);

        $this->laraBug = new LaraBug($this->client = new LaraBugClient('login_key', 'project_key'));
    }

    #[Test]
    public function a_coded_exception_sends_its_code_as_a_string()
    {
        $this->laraBug->handle(new RuntimeException('Gateway refused', 42));

        $this->assertSame('42', $this->sentException()['code']);
    }

    #[Test]
    public function an_exception_coded_zero_sends_no_code()
    {
        $this->laraBug->handle(new RuntimeException('Gateway refused', 0));

        $this->assertArrayNotHasKey('code', $this->sentException());
    }

    #[Test]
    public function a_query_exception_sends_its_sqlstate_as_the_code()
    {
        try {
            DB::connection('testing')->select('select * from missing_table');
        } catch (QueryException $exception) {
            $this->laraBug->handle($exception);
        }

        $this->assertSame('HY000', $exception->getCode());
        $this->assertSame('HY000', $this->sentException()['code']);
    }

    #[Test]
    public function an_exception_that_names_its_fingerprint_sends_it()
    {
        $this->laraBug->handle($this->fingerprinted('payment-gateway-timeout'));

        $this->assertSame('payment-gateway-timeout', $this->sentException()['fingerprint']);
    }

    #[Test]
    public function a_registered_callback_sends_the_fingerprint_it_returns()
    {
        LaraBug::fingerprintUsing(fn (Throwable $exception) => "gateway:{$exception->getMessage()}");

        $this->laraBug->handle(new RuntimeException('mollie'));

        $this->assertSame('gateway:mollie', $this->sentException()['fingerprint']);
    }

    #[Test]
    public function the_exceptions_own_fingerprint_wins_over_the_callback()
    {
        LaraBug::fingerprintUsing(fn () => 'from-callback');

        $this->laraBug->handle($this->fingerprinted('from-exception'));

        $this->assertSame('from-exception', $this->sentException()['fingerprint']);
    }

    #[Test]
    public function an_exception_that_answers_null_leaves_the_fingerprint_to_the_callback()
    {
        LaraBug::fingerprintUsing(fn () => 'from-callback');

        $this->laraBug->handle($this->fingerprinted(null));

        $this->assertSame('from-callback', $this->sentException()['fingerprint']);
    }

    #[Test]
    public function a_callback_that_throws_still_sends_the_report_without_a_fingerprint()
    {
        LaraBug::fingerprintUsing(fn () => throw new RuntimeException('Callback is broken'));

        $this->laraBug->handle(new RuntimeException('Gateway refused'));

        $this->assertArrayNotHasKey('fingerprint', $this->sentException());
    }

    #[Test]
    public function an_exception_whose_fingerprint_throws_still_sends_the_report_without_a_fingerprint()
    {
        LaraBug::fingerprintUsing(fn () => 'from-callback');

        $this->laraBug->handle(new class () extends Exception implements Fingerprintable {
            public function larabugFingerprint(): ?string
            {
                throw new RuntimeException('Fingerprint is broken');
            }
        });

        $this->assertArrayNotHasKey('fingerprint', $this->sentException());
    }

    #[Test]
    public function an_overlong_fingerprint_is_cut_to_190_characters()
    {
        LaraBug::fingerprintUsing(fn () => str_repeat('é', 300));

        $this->laraBug->handle(new RuntimeException('Gateway refused'));

        $this->assertSame(str_repeat('é', 190), $this->sentException()['fingerprint']);
    }

    #[Test]
    public function a_fingerprint_that_is_empty_or_not_utf8_is_left_out()
    {
        LaraBug::fingerprintUsing(fn () => '  ');
        $this->laraBug->handle(new RuntimeException('Blank'));

        LaraBug::fingerprintUsing(fn () => md5('binary', true));
        $this->laraBug->handle(new RuntimeException('Binary'));

        $this->client->assertRequestsSent(2);

        foreach ($this->client->requests() as $request) {
            $this->assertArrayNotHasKey('fingerprint', $request['exception']);
        }
    }

    #[Test]
    public function a_javascript_error_carries_neither_code_nor_fingerprint()
    {
        LaraBug::fingerprintUsing(fn () => 'from-callback');

        $this->laraBug->handle(new ErrorException('Uncaught TypeError', 7), 'javascript', [
            'url' => 'https://example.com',
            'file' => 'app.js',
            'message' => 'Uncaught TypeError',
            'stack' => '',
            'line' => 1,
        ]);

        $this->assertArrayNotHasKey('code', $this->sentException());
        $this->assertArrayNotHasKey('fingerprint', $this->sentException());
    }

    #[Test]
    public function without_a_code_or_a_fingerprint_the_report_is_unchanged()
    {
        $exception = new RuntimeException('Gateway refused');

        $this->laraBug->handle($exception);

        $this->assertSame(
            array_keys($this->laraBug->getExceptionData($exception)),
            array_keys($this->sentException()),
        );
    }

    /** @return array<string, mixed> */
    protected function sentException(): array
    {
        $this->client->assertRequestsSent(1);

        return $this->client->requests()[0]['exception'];
    }

    protected function fingerprinted(?string $fingerprint): Exception
    {
        return new class ($fingerprint) extends Exception implements Fingerprintable {
            public function __construct(private ?string $fingerprint)
            {
                parent::__construct('Payment gateway timed out');
            }

            public function larabugFingerprint(): ?string
            {
                return $this->fingerprint;
            }
        };
    }
}
