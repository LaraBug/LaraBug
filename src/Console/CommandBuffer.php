<?php

declare(strict_types=1);

namespace LaraBug\Console;

use LaraBug\Support\RecordBuffer;
use Psr\Http\Message\ResponseInterface;

/**
 * Batches finished command records, sent as a commands_batch.
 */
class CommandBuffer extends RecordBuffer
{
    protected function configSection(): string
    {
        return 'commands';
    }

    protected function deliver(array $records): ?ResponseInterface
    {
        return $this->client->reportCommands($records);
    }
}
