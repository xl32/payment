<?php

declare(strict_types=1);

namespace CodeIT\PaymentTest\Support;

use CodeIT\Utils\Registry;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\Pdo\Pdo as PdoDriver;
use Laminas\ServiceManager\ServiceManager;

/**
 * A fresh in-memory SQLite database with the package schema, registered where
 * codeit/base models look for it (Registry 'sm' -> 'dbAdapter').
 */
final class Database
{
    public static function create(): Adapter
    {
        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        // MySQL named locks used by AppTable::getLock(); one connection, so always granted.
        $pdo->createFunction('GET_LOCK', static fn (): int => 1, 2);
        $pdo->createFunction('RELEASE_LOCK', static fn (): int => 1, 1);
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sqlite.sql'));

        $adapter = new Adapter(new PdoDriver($pdo));
        Registry::set('sm', new ServiceManager(['services' => ['dbAdapter' => $adapter]]));

        return $adapter;
    }
}
