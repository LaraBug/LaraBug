<?php

namespace LaraBug\Tests;

/**
 * Guzzle 7.19.1 is the first release without a known advisory, and still runs
 * on PHP 7.2.5 and up, so it covers every PHP version 3.x supports. Guzzle 6
 * is end of life and gets no fixes.
 */
class GuzzleFloorTest extends TestCase
{
    /** @test */
    public function composer_json_requires_guzzle_7_19_1_or_newer_within_7()
    {
        $composer = json_decode(file_get_contents(__DIR__.'/../composer.json'), true);

        $this->assertSame('^7.19.1', $composer['require']['guzzlehttp/guzzle']);
    }

    /** @test */
    public function the_installed_guzzle_is_at_least_7_19_1()
    {
        if (! class_exists(\Composer\InstalledVersions::class)) {
            $this->markTestSkipped('Composer 1 has no InstalledVersions.');
        }

        $version = \Composer\InstalledVersions::getVersion('guzzlehttp/guzzle');

        $this->assertTrue(version_compare($version, '7.19.1', '>='), "guzzle {$version} is installed");
        $this->assertTrue(version_compare($version, '8.0.0', '<'), "guzzle {$version} is installed");
    }
}
