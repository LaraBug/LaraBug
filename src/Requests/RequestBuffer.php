<?php

declare(strict_types=1);

namespace LaraBug\Requests;

use Throwable;
use LaraBug\Support\RecordBuffer;
use Psr\Http\Message\ResponseInterface;

/**
 * Batches finished request records, sent as a requests_batch.
 */
class RequestBuffer extends RecordBuffer
{
    /**
     * A failure of the SDK's own work on a request record, such as an EXPLAIN
     * the database refused. Reported the way a failed flush is, so it stays
     * silent unless jobs.report_buffer_errors asks for it. Nothing was lost:
     * the record goes out without what failed.
     */
    public function reportFailure(Throwable $e): void
    {
        $this->reportError($e, 0);
    }

    protected function configSection(): string
    {
        return 'requests';
    }

    protected function deliver(array $records): ?ResponseInterface
    {
        return $this->client->reportRequests($records);
    }
}
