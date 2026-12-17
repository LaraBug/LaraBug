<?php

declare(strict_types=1);

namespace LaraBug\Console;

use LaraBug\Support\RecordBuffer;
use Psr\Http\Message\ResponseInterface;

/**
 * Batches finished scheduled task records, sent as a scheduled_tasks_batch.
 *
 * Its own buffer rather than the command one, because the two are told apart
 * on the way out by which sender they use. The scheduler runs inside a single
 * schedule:run process, so the shutdown flush is what sends most of these.
 */
class ScheduledTaskBuffer extends RecordBuffer
{
    protected function configSection(): string
    {
        return 'schedule';
    }

    protected function deliver(array $records): ?ResponseInterface
    {
        return $this->client->reportScheduledTasks($records);
    }
}
