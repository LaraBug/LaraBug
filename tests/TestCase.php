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
