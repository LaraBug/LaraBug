<?php

namespace LaraBug\Tests;

use LaraBug\ServiceProvider;
use Illuminate\Foundation\Application;

class TestCase extends \Orchestra\Testbench\TestCase
{
    /**
     * Setup the test environment.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        static::forgetSleepingExceptions();
    }

    /**
     * LaraBug remembers reported exceptions for the life of the process, which
     * in a test run would carry over from one test to the next.
     */
    protected static function forgetSleepingExceptions(): void
    {
        $property = new \ReflectionProperty(\LaraBug\LaraBug::class, 'sleeping');
        $property->setAccessible(true);
        $property->setValue(null, []);

        // Likewise whether the server's ask for the lockfile was taken up.
        $property = new \ReflectionProperty(\LaraBug\Cve\LockfileSender::class, 'answered');
        $property->setAccessible(true);
        $property->setValue(null, false);

        // And whether the process looked for leftovers of earlier versions.
        $property = new \ReflectionProperty(\LaraBug\Support\LeftoverCleaner::class, 'checked');
        $property->setAccessible(true);
        $property->setValue(null, false);
    }

    /**
     * @param Application $app
     * @return array
     */
    protected function getPackageProviders($app)
    {
        return [ServiceProvider::class];
    }
}
