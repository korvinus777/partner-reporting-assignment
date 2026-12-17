<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * A cached configuration ignores the in-memory database of phpunit.xml, so
     * RefreshDatabase would wipe the real one. Stop before it gets the chance.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if ($app->configurationIsCached()) {
            throw new RuntimeException('The configuration is cached. Run the tests with "composer test", or run "php artisan config:clear" first.');
        }

        return $app;
    }
}
