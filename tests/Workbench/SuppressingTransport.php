<?php

namespace Workbench\App;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * A transport that will not mail the address it is asked to, the way one in
 * front of a suppression list does: it returns nothing rather than throwing,
 * so the sending event fires, the sent event never comes and no exception
 * does either.
 */
class SuppressingTransport implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return null;
    }

    public function __toString(): string
    {
        return 'suppressing';
    }
}
