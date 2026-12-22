<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** RefreshDatabase empties whatever it is pointed at: only the Pest database will do. */
    public function createApplication()
    {
        $app = parent::createApplication();
        $database = $app['config']->get('database.connections.mysql.database');
        if ($database !== 'kanthuvatti_pest') {
            throw new \RuntimeException("Tests run only on kanthuvatti_pest, not {$database}.");
        }

        return $app;
    }
}
