<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use LaraBug\ServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Console\Events\CommandStarting;
use Workbench\App\Providers\SetsLaraBugKeysDuringBoot;

/**
 * Keys an application sets from somewhere of its own (a secrets store read in
 * a provider's boot) are not in the config yet when this package boots. They
 * are by the time every provider has booted, which is when they are read again.
 */
class KeysSetDuringBootTest extends TestCase
{
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('larabug.login_key', '');
        $app['config']->set('larabug.project_key', '');
    }

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, SetsLaraBugKeysDuringBoot::class];
    }

    #[Test]
    public function the_application_is_listened_to_once_every_provider_has_booted()
    {
        $this->assertNotSame([], $this->ourListeners(CommandStarting::class));
        $this->assertNotSame([], $this->ourListeners(JobProcessing::class));
    }
}
