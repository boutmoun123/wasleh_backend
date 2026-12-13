<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        if (! in_array($connection, ['sqlite', 'testing_mysql', 'testing_pgsql'], true)) {
            throw new LogicException('Tests require an isolated SQLite memory or dedicated testing connection.');
        }
        if ($connection === 'sqlite' && $app['config']->get('database.connections.sqlite.database') !== ':memory:') {
            throw new LogicException('SQLite tests must use :memory:.');
        }
        if ($connection === 'testing_mysql') {
            $settings = $app['config']->get('database.connections.testing_mysql');
            if (! preg_match('/^wasla_test[a-z0-9_]*$/', $settings['database']) || ! in_array($settings['host'], ['127.0.0.1', 'localhost'], true)) {
                throw new LogicException('MySQL tests require a local dedicated database named wasla_test*.');
            }
        }
        if ($app['config']->get('database.default') === 'testing_pgsql') {
            $database = $app['config']->get('database.connections.testing_pgsql.database');
            if (! is_string($database) || ! preg_match('/^wasla_test[a-z0-9_]*$/', $database)) {
                throw new LogicException('PostgreSQL tests require a dedicated database whose name starts with wasla_test.');
            }
        }

        return $app;
    }
}
