<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Sets the keys the way an application reading them from a secrets store
 * would: during boot, after this package has booted.
 */
class SetsLaraBugKeysDuringBoot extends ServiceProvider
{
    public function boot(): void
    {
        config(['larabug.login_key' => 'login-key', 'larabug.project_key' => 'project-key']);
    }
}
