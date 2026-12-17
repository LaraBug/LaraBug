<?php

namespace LaraBug\Tests;

use LaraBug\Http\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use LaraBug\Http\Compression;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class CompressionTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface}> */
    protected array $sent = [];

    public function setUp(): void
    {
        parent::setUp();

        config([
            'larabug.server' => 'https://larabug.test/api/log',
        ]);
    }

    #[Test]
    public function a_body_is_compressed_from_the_first_send()
    {
        $client = $this->client([$this->newServer(200)]);

        $client->reportRequests($this->records());

        $this->assertSame('gzip', $this->sent[0]['request']->getHeaderLine('Content-Encoding'));
        $this->assertSame($this->recordsJson(), gzdecode((string) $this->sent[0]['request']->getBody()));
        $this->assertSame('application/json', $this->sent[0]['request']->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function a_server_from_before_compression_costs_one_extra_send_per_process()
    {
        $client = $this->client([new Response(404), new Response(200), new Response(200), new Response(200)]);

        foreach (range(1, 3) as $send) {
            $client->reportRequests($this->records());
        }

        $this->assertCount(4, $this->sent);
        $this->assertSame('gzip', $this->sent[0]['request']->getHeaderLine('Content-Encoding'));

        foreach (array_slice($this->sent, 1) as $sent) {
            $this->assertFalse($sent['request']->hasHeader('Content-Encoding'));
            $this->assertSame($this->recordsJson(), (string) $sent['request']->getBody());
        }
    }

    #[Test]
    public function what_the_server_said_does_not_outlive_the_process()
    {
        $this->client([new Response(404), new Response(200)])->reportRequests($this->records());

        Compression::reset();

        $this->sent = [];
        $this->client([$this->newServer(200)])->reportRequests($this->records());

        $this->assertSame('gzip', $this->sent[0]['request']->getHeaderLine('Content-Encoding'));
    }

    #[Test]
    public function a_server_that_says_it_reads_gzip_again_is_sent_gzip_again()
    {
        $client = $this->client([new Response(404), new Response(200), $this->newServer(200), $this->newServer(200)]);

        $client->reportRequests($this->records());
        $client->reportRequests($this->records());
        $client->reportRequests($this->records());

        $this->assertFalse($this->sent[2]['request']->hasHeader('Content-Encoding'));
        $this->assertSame('gzip', $this->sent[3]['request']->getHeaderLine('Content-Encoding'));
    }

    #[Test]
    public function compression_can_be_switched_off()
    {
        config(['larabug.compression.enabled' => false]);

        $client = $this->client([$this->newServer(200), $this->newServer(200)]);

        $client->reportRequests($this->records());
        $client->reportRequests($this->records());

        $this->assertFalse($this->sent[1]['request']->hasHeader('Content-Encoding'));
    }

    #[Test]
    public function a_body_below_the_threshold_is_sent_as_it_is()
    {
        $client = $this->client([$this->newServer(200), $this->newServer(200)]);

        $client->reportRequests($this->records());
        $client->report(['exception' => 'Small']);

        $this->assertFalse($this->sent[1]['request']->hasHeader('Content-Encoding'));
        $this->assertSame('Small', json_decode((string) $this->sent[1]['request']->getBody(), true)['exception']);
    }

    #[Test]
    #[DataProvider('refusalsOfTheCompressedBody')]
    public function a_body_the_server_could_not_read_compressed_is_sent_once_more_as_it_is(Response $refusal)
    {
        $client = $this->client([$this->newServer(200), $refusal, new Response(200)]);

        $client->reportRequests($this->records());
        $response = $client->reportRequests($this->records());

        $this->assertSame(200, $response?->getStatusCode());
        $this->assertCount(3, $this->sent);
        $this->assertSame('gzip', $this->sent[1]['request']->getHeaderLine('Content-Encoding'));
        $this->assertFalse($this->sent[2]['request']->hasHeader('Content-Encoding'));
        $this->assertSame($this->recordsJson(), (string) $this->sent[2]['request']->getBody());
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function refusalsOfTheCompressedBody(): array
    {
        return [
            'a server downgraded to one from before compression, 404' => [new Response(404)],
            'a server downgraded to one from before compression, 422' => [new Response(422)],
            'not valid gzip, after something in between mangled it' => [new Response(400, ['Accept-Encoding' => 'gzip'])],
            'inflates past the cap' => [new Response(413, ['Accept-Encoding' => 'gzip'])],
            'an encoding the server does not read' => [new Response(415)],
        ];
    }

    #[Test]
    public function a_server_that_no_longer_reads_gzip_is_sent_plain_bodies_from_then_on()
    {
        $client = $this->client([$this->newServer(200), new Response(404), new Response(200), new Response(200)]);

        $client->reportRequests($this->records());
        $client->reportRequests($this->records());
        $client->reportRequests($this->records());

        $this->assertCount(4, $this->sent);
        $this->assertFalse($this->sent[3]['request']->hasHeader('Content-Encoding'));
    }

    #[Test]
    public function a_body_too_large_to_inflate_does_not_stop_the_next_one_being_compressed()
    {
        $client = $this->client([
            $this->newServer(200),
            new Response(413, ['Accept-Encoding' => 'gzip']),
            $this->newServer(200),
            $this->newServer(200),
        ]);

        $client->reportRequests($this->records());
        $client->reportRequests($this->records());
        $client->reportRequests($this->records());

        $this->assertSame('gzip', $this->sent[3]['request']->getHeaderLine('Content-Encoding'));
    }

    #[Test]
    #[DataProvider('refusalsThatAreNotAboutTheBody')]
    public function a_refusal_that_is_not_about_the_body_is_not_sent_again(Response $refusal)
    {
        $client = $this->client([$this->newServer(200), $refusal]);

        $client->reportRequests($this->records());
        $response = $client->reportRequests($this->records());

        $this->assertSame($refusal->getStatusCode(), $response?->getStatusCode());
        $this->assertCount(2, $this->sent);
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function refusalsThatAreNotAboutTheBody(): array
    {
        return [
            'over the plan limit' => [new Response(402, ['Accept-Encoding' => 'gzip'])],
            'an invalid key' => [new Response(401, ['Accept-Encoding' => 'gzip'])],
            'rate limited' => [new Response(429, ['Retry-After' => '1'])],
            'a server error' => [new Response(503)],
        ];
    }

    #[Test]
    public function a_server_error_from_something_in_front_of_the_server_is_not_taken_as_its_word()
    {
        $client = $this->client([$this->newServer(200), new Response(502), $this->newServer(200)]);

        $client->reportRequests($this->records());
        $client->reportRequests($this->records());
        $client->reportRequests($this->records());

        $this->assertSame('gzip', $this->sent[2]['request']->getHeaderLine('Content-Encoding'));
    }

    #[Test]
    public function a_body_that_cannot_be_encoded_is_dropped_without_a_send()
    {
        $client = $this->client([$this->newServer(200)]);

        $this->assertNull($client->report(['exception' => "\xB1\x31 not UTF-8"]));
        $this->assertSame([], $this->sent);
    }

    protected function newServer(int $status): Response
    {
        return new Response($status, ['Accept-Encoding' => 'gzip'], '{"accepted":1}');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function records(): array
    {
        return array_map(fn (int $number) => [
            'method' => 'GET',
            'route_path' => 'orders/{order}',
            'path' => "/orders/{$number}",
            'status_code' => 200,
            'duration_ms' => 12.5,
        ], range(1, 50));
    }

    protected function recordsJson(): string
    {
        return json_encode([
            'type' => 'requests_batch',
            'project' => 'project-key',
            'requests' => $this->records(),
            'count' => 50,
        ]);
    }

    /**
     * @param  array<int, Response>  $responses
     */
    protected function client(array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new Client('login-key', 'project-key', new GuzzleClient(['handler' => $stack]));
    }
}
