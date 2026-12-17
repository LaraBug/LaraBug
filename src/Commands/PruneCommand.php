<?php

namespace LaraBug\Commands;

use Illuminate\Console\Command;
use LaraBug\Support\StoragePruner;

class PruneCommand extends Command
{
    protected $signature = 'larabug:prune
        {--dry-run : List the files without deleting them}';

    protected $description = 'Delete the files LaraBug left in the file cache, including those of earlier versions.';

    public function handle(StoragePruner $pruner): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $paths = $pruner->prune($dryRun);

        foreach ($paths as $path) {
            $this->line($path);
        }

        $this->info(($dryRun ? 'Would delete ' : 'Deleted ').count($paths).' '.(count($paths) === 1 ? 'file.' : 'files.'));

        return 0;
    }
}
