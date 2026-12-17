<?php

namespace LaraBug\Commands;

use LaraBug\Support\Leftovers;
use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'larabug:prune
        {--dry-run : List what would be removed without removing it}';

    protected $description = 'Remove what earlier versions of LaraBug left in the application: files in storage and cache entries';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $removed = Leftovers::prune($dryRun);

        foreach ($removed as $path => $what) {
            $this->line(($dryRun ? 'Would remove ' : 'Removed ')."{$this->relative($path)} ({$what})");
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
