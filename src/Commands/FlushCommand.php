<?php

namespace LaraBug\Commands;

use LaraBug\Http\Client;
use LaraBug\Http\FlushStop;
use LaraBug\Http\LocalFiles;
use LaraBug\Http\RetryBuffer;
use Illuminate\Console\Command;

class FlushCommand extends Command
{
    protected $signature = 'larabug:flush
        {--prune : Remove the files LaraBug no longer needs instead of sending anything}
        {--all : With --prune, remove everything LaraBug keeps on disk, events that were never sent included}
        {--dry-run : With --prune, list what would be removed without removing it}';

    protected $description = 'Send the events LaraBug kept while its server could not take them, or remove what LaraBug keeps on disk';

    /**
     * Always exits 0. A server that is still down is the reason the events are
     * waiting, not a failure on this side, and a failed exit would have the
     * scheduler report it to that same server every minute it lasts.
     */
    public function handle(Client $client): int
    {
        if ($this->option('prune') || $this->option('all') || $this->option('dry-run')) {
            return $this->prune();
        }

        $retryBuffer = RetryBuffer::fromConfig();

        if ($retryBuffer === null) {
            $this->comment('[LaraBug] The retry buffer is disabled, nothing to send. `php artisan larabug:flush --prune` removes what it kept');

            return self::SUCCESS;
        }

        $waiting = $retryBuffer->count();

        if ($waiting === 0) {
            $this->info('[LaraBug] Nothing is waiting to be sent');

            return self::SUCCESS;
        }

        $this->info("[LaraBug] Sending {$waiting} kept ".str('event')->plural($waiting).'...');

        $result = $retryBuffer->flush($client);

        $sent = "[LaraBug] Sent {$result->sent}, {$result->remaining} still waiting";

        if ($result->discarded > 0) {
            $sent .= ", {$result->discarded} discarded as too old or refused by the server";
        }

        $this->info($sent);

        match ($result->stoppedBy) {
            FlushStop::Locked => $this->comment('[LaraBug] Another process is sending them right now'),
            FlushStop::Paused => $this->warn('[LaraBug] The server was down or asked to wait, nothing is sent until '.date('H:i:s', $retryBuffer->pausedUntil())),
            FlushStop::Unreachable => $this->warn('[LaraBug] Could not reach the server, the rest is kept for the next run'),
            FlushStop::Slow => $this->warn('[LaraBug] The server is answering slowly, the rest is kept for the next run'),
            FlushStop::ServerError => $this->warn('[LaraBug] The server answered with an error again, the rest is kept for the next run'),
            FlushStop::RateLimited => $this->warn('[LaraBug] This project is sending faster than its plan\'s rate limit, the rest is kept for the next run'),
            FlushStop::Limit, null => null,
        };

        return self::SUCCESS;
    }

    protected function prune(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $removed = LocalFiles::prune((bool) $this->option('all'), $dryRun);

        foreach ($removed as $path => $reason) {
            $this->line(($dryRun ? 'Would remove ' : 'Removed ').$this->relative($path)." ({$reason})");
        }

        $count = count($removed);
        $files = str('file')->plural($count);

        if ($dryRun) {
            $this->info("[LaraBug] {$count} {$files} would be removed, nothing was removed");

            return self::SUCCESS;
        }

        $this->info("[LaraBug] Removed {$count} {$files}");

        return self::SUCCESS;
    }

    protected function relative(string $path): string
    {
        $base = rtrim(base_path(), '/\\').DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
