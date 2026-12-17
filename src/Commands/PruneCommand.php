<?php

namespace LaraBug\Commands;

use Illuminate\Console\Command;
use LaraBug\Support\LeftoverCleaner;

class PruneCommand extends Command
{
    protected $signature = 'larabug:prune
        {--dry-run : List the files without deleting them}';

    protected $description = 'Delete the files earlier 3.x versions of LaraBug left in the file cache.';

    public function handle(LeftoverCleaner $cleaner): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $paths = $cleaner->clean($dryRun);

        foreach ($paths as $path) {
            $this->line($path);
        }

        $this->info(($dryRun ? 'Would delete ' : 'Deleted ').count($paths).' '.(count($paths) === 1 ? 'file.' : 'files.'));

        return 0;
    }
}
