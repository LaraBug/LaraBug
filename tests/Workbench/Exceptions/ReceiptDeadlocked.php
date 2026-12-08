<?php

namespace Workbench\App\Exceptions;

use RuntimeException;
use LaraBug\Concerns\Fingerprintable;

/**
 * A deadlock while delivering a receipt, coded with its SQLSTATE the way a
 * database exception is, and grouped into one issue whatever the message.
 */
class ReceiptDeadlocked extends RuntimeException implements Fingerprintable
{
    protected $code = '40001';

    public function larabugFingerprint(): ?string
    {
        return 'receipt-deadlocked';
    }
}
