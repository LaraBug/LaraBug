<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use LaraBug\Support\RecordBuffer;
use LaraBug\Console\CommandBuffer;
use LaraBug\Requests\RequestBuffer;
use LaraBug\Tests\Mocks\MeteredClient;
use PHPUnit\Framework\Attributes\Test;
use LaraBug\Console\ScheduledTaskBuffer;
use PHPUnit\Framework\Attributes\DataProvider;

class RecordBufferTest extends TestCase
{
    /**
     * @return array<string, array{class-string<RecordBuffer>, string, string}>
     */
    public static function buffers(): array
    {
        return [
            'requests' => [RequestBuffer::class, 'requests', 'requests_batch'],
            'commands' => [CommandBuffer::class, 'commands', 'commands_batch'],
            'scheduled tasks' => [ScheduledTaskBuffer::class, 'schedule', 'scheduled_tasks_batch'],
        ];
    }

    #[Test]
    #[DataProvider('buffers')]
    public function each_buffer_sends_a_full_batch_of_its_own_kind(string $buffer, string $section, string $type)
    {
        $client = new MeteredClient();

        /** @var RecordBuffer $records */
        $records = new $buffer($client, [$section => ['batch_size' => 2]]);

        $records->add(['id' => 1]);

        $client->assertRequestsSent(0);
        $this->assertCount(1, $records);

        $records->add(['id' => 2]);

        $client->assertRequestsSent(1);
        $this->assertSame($type, $client->lastRequest()['type']);
        $this->assertCount(0, $records);
    }

    #[Test]
    #[DataProvider('buffers')]
    public function a_flush_sends_what_is_left(string $buffer, string $section, string $type)
    {
        $client = new MeteredClient();

        /** @var RecordBuffer $records */
        $records = new $buffer($client, [$section => ['batch_size' => 20]]);

        $records->add(['id' => 1]);
        $records->flush();
        $records->flush();

        $client->assertRequestsSent(1);
        $this->assertSame([['id' => 1]], array_values($client->lastRequest())[1]);
    }
}
