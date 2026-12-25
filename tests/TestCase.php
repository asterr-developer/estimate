<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['db']->connection();
        if ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('SQLite tests require DB_DATABASE=:memory:.');
        }

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)
            && !preg_match('/(?:^|_)(?:test|testing)(?:_\d+)?$/i', $connection->getDatabaseName())) {
            throw new \RuntimeException('Use a dedicated database ending in _test or _testing.');
        }

        return $app;
    }
}
