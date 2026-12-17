<?php

namespace LaraBug\Commands;

use Illuminate\Console\Command;

/**
 * @deprecated The retry buffer it sent from is gone. Kept so a deploy script
 *             or a schedule that still calls it keeps working, and removes
 *             what the buffer of an earlier version kept.
 */
class FlushCommand extends Command
{
    protected $signature = 'larabug:flush
        {--dry-run : List what would be removed without removing it}';

    protected $description = 'Deprecated: LaraBug no longer keeps events to send later. Runs larabug:prune';

    protected $hidden = true;

    public function handle(): int
    {
        $this->comment('[LaraBug] larabug:flush is deprecated: LaraBug no longer keeps events on disk. Running larabug:prune instead');

        return $this->call('larabug:prune', ['--dry-run' => $this->option('dry-run')]);
    }
}
