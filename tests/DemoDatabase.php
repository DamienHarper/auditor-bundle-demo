<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Empties the test database (SQLite, as the demo) before each test (the schema is created once, by tests/bootstrap.php): the tables of the
 * blog, the audit tables and the index of the audit roots. For a KernelTestCase or a WebTestCase.
 */
trait DemoDatabase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var Connection $connection */
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('PRAGMA foreign_keys = OFF');
        $tables = $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'doctrine_migration_versions'");
        foreach ($tables as $table) {
            $connection->executeStatement('DELETE FROM '.$connection->quoteSingleIdentifier($table));
        }
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        // a WebTestCase creates its client after this
        static::ensureKernelShutdown();
    }

    /**
     * Flushes the changes made to the entities of the test, one action of the audit trail.
     */
    protected static function flush(): void
    {
        static::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /**
     * Loads the demo data as `bin/console app:fixtures:load` does: 16 lots, one action each.
     */
    protected static function loadDemoData(): void
    {
        $application = new Application(static::bootKernel());
        $tester = new CommandTester($application->find('app:fixtures:load'));
        $tester->execute([], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
    }
}
