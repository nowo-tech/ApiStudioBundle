<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Database;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Doctrine\TablePrefixSubscriber;
use Nowo\ApiStudioBundle\Service\SchemaSyncService;
use Nowo\ApiStudioBundle\Tests\Support\ForeignKeyOrphanProbe;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_values;
use function file_get_contents;
use function getenv;
use function is_string;
use function sprintf;
use function str_contains;
use function version_compare;

/**
 * 1.30: the index statements of docs/UPGRADING.md ("To 1.30.0") turn 1.29 `folder` and `request_history` tables
 * (`history.scope: user`) into exactly what the 1.30 mapping creates (no schema diff afterwards), and both foreign keys
 * refuse a missing parent again. The 1.29 layout is rebuilt first from a fresh 1.30 schema (the composite index led by
 * the foreign key column ahead of its single-column one); on MySQL 9.7 it accepts a folder of no service and a run of no
 * endpoint, which the orphan check queries of the guide find. Every statement is in the guide verbatim. SQLite
 * always; MySQL 8.4 and 9.7, MariaDB 11.4 and PostgreSQL 16 when their AS_*_URL are set.
 */
#[CoversNothing]
final class ForeignKeyIndexOrderDdlTest extends TestCase
{
    use ScopeOrmTrait;

    /**
     * 1.29's indexes of the two tables, in their key order (rebuilds an old install from a fresh 1.30 schema): the
     * composite index led by the foreign key column before its single-column one, as Doctrine created them.
     */
    public const LAYOUT_129 = [
        'mysql' => [
            'ALTER TABLE api_studio_folder DROP INDEX api_studio_idx_folder_parent_service, DROP INDEX IDX_A1E4B7ACED5CA9E6, DROP INDEX IDX_A1E4B7AC727ACA70, ADD INDEX api_studio_idx_folder_service_parent (service_id, parent_id, sort_order), ADD INDEX IDX_A1E4B7ACED5CA9E6 (service_id), ADD INDEX IDX_A1E4B7AC727ACA70 (parent_id)',
            'ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_actor_endpoint, DROP INDEX IDX_11E70A9F21AF7E36, ADD INDEX api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at), ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id)',
        ],
        'other' => [
            'DROP INDEX api_studio_idx_folder_parent_service',
            'CREATE INDEX api_studio_idx_folder_service_parent ON api_studio_folder (service_id, parent_id, sort_order)',
            'DROP INDEX api_studio_idx_history_actor_endpoint',
            'CREATE INDEX api_studio_idx_history_endpoint_actor ON api_studio_request_history (endpoint_id, executed_by, executed_at)',
        ],
    ];

    /** The documented upgrade (docs/UPGRADING.md, "To 1.30.0"). */
    public const UPGRADE = [
        'mysql' => [
            'ALTER TABLE api_studio_folder DROP INDEX api_studio_idx_folder_service_parent, ADD INDEX api_studio_idx_folder_parent_service (parent_id, service_id, sort_order)',
            'ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_endpoint_actor, ADD INDEX api_studio_idx_history_actor_endpoint (executed_by, endpoint_id, executed_at)',
        ],
        'other' => [
            'DROP INDEX api_studio_idx_folder_service_parent',
            'CREATE INDEX api_studio_idx_folder_parent_service ON api_studio_folder (parent_id, service_id, sort_order)',
            'CREATE INDEX IF NOT EXISTS IDX_A1E4B7ACED5CA9E6 ON api_studio_folder (service_id)',
            'DROP INDEX api_studio_idx_history_endpoint_actor',
            'CREATE INDEX api_studio_idx_history_actor_endpoint ON api_studio_request_history (executed_by, endpoint_id, executed_at)',
            'CREATE INDEX IF NOT EXISTS IDX_11E70A9F21AF7E36 ON api_studio_request_history (endpoint_id)',
        ],
    ];

    /** The documented upgrade on MySQL / MariaDB when a table has no single-column foreign key index. */
    public const UPGRADE_WITHOUT_SINGLE_INDEX = [
        'ALTER TABLE api_studio_folder ADD INDEX IDX_A1E4B7ACED5CA9E6 (service_id), DROP INDEX api_studio_idx_folder_service_parent, ADD INDEX api_studio_idx_folder_parent_service (parent_id, service_id, sort_order)',
        'ALTER TABLE api_studio_request_history ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id), DROP INDEX api_studio_idx_history_endpoint_actor, ADD INDEX api_studio_idx_history_actor_endpoint (executed_by, endpoint_id, executed_at)',
    ];

    /** `history.scope` switched back to `endpoint` with the 1.29 index still there: it is only dropped. */
    public const DROP_AFTER_SCOPE_SWITCH = [
        'mysql' => [
            'ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_endpoint_actor',
        ],
        'other' => [
            'DROP INDEX api_studio_idx_history_endpoint_actor',
            'CREATE INDEX IF NOT EXISTS IDX_11E70A9F21AF7E36 ON api_studio_request_history (endpoint_id)',
        ],
    ];

    /** The same on MySQL / MariaDB when the table has no single-column foreign key index. */
    public const DROP_AFTER_SCOPE_SWITCH_WITHOUT_SINGLE_INDEX = 'ALTER TABLE api_studio_request_history ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id), DROP INDEX api_studio_idx_history_endpoint_actor';

    /** The guide's query that tells whether the 1.29 history index is there. */
    public const HAS_HISTORY_INDEX = [
        'mysql'      => "SHOW INDEX FROM api_studio_request_history WHERE Key_name = 'api_studio_idx_history_endpoint_actor'",
        'postgresql' => "SELECT indexname FROM pg_indexes WHERE indexname = 'api_studio_idx_history_endpoint_actor'",
        'sqlite'     => "SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'api_studio_idx_history_endpoint_actor'",
    ];

    public const ORPHAN_FOLDERS = 'SELECT f.id, f.service_id FROM api_studio_folder f LEFT JOIN api_studio_service s ON s.id = f.service_id WHERE s.id IS NULL';

    public const ORPHAN_HISTORY = 'SELECT h.id, h.endpoint_id FROM api_studio_request_history h LEFT JOIN api_studio_endpoint e ON e.id = h.endpoint_id WHERE e.id IS NULL';

    /** @return iterable<string, array{string|null}> */
    public static function servers(): iterable
    {
        foreach (['SQLite' => null, 'MySQL 8.4' => 'AS_MYSQL_URL', 'MySQL 9.7' => 'AS_MYSQL97_URL', 'MariaDB 11.4' => 'AS_MARIADB_URL', 'PostgreSQL 16' => 'AS_POSTGRES_URL'] as $name => $variable) {
            yield $name => [$variable];
        }
    }

    #[DataProvider('servers')]
    public function testTheDocumentedStatementsFixA129Schema(?string $variable): void
    {
        [$manager, $tool, $metadata] = $this->freshSchema($variable);
        $connection                  = $manager->getConnection();
        $service                     = new SchemaSyncService($manager);

        try {
            // A fresh 1.30 schema: no diff (DBAL 3 on PostgreSQL lists CREATE SEQUENCE of the existing sequences, which
            // `getSyncSchemaSql()` filters; compared as is).
            $fresh = $service->getUpdateSchemaSql();
            foreach ($fresh as $sql) {
                self::assertStringStartsWith('CREATE SEQUENCE ', $sql);
            }
            $this->execute($connection, self::LAYOUT_129[$this->platform($connection)]);

            $probe = new ForeignKeyOrphanProbe($connection);
            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                self::assertSame([
                    'api_studio_folder(service_id) -> api_studio_service: first index api_studio_idx_folder_service_parent (service_id, parent_id, sort_order), parent_id nullable',
                    'api_studio_request_history(endpoint_id) -> api_studio_endpoint: first index api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at), executed_by nullable',
                ], $probe->compositeFirstIndexes());
            }
            self::assertSame($this->isMySql97($connection) ? [
                'api_studio_folder(service_id) -> api_studio_service',
                'api_studio_request_history(endpoint_id) -> api_studio_endpoint',
            ] : [], $probe->orphansAccepted());
            $this->assertOrphanQueriesFindRowsOfNoParent($connection);

            $this->execute($connection, self::UPGRADE[$this->platform($connection)]);
            self::assertSame($fresh, $service->getUpdateSchemaSql(), 'the same schema as a fresh 1.30 install');
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->compositeFirstIndexes());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        } finally {
            $tool->dropSchema($metadata);
            $connection->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mysqlServers(): iterable
    {
        foreach (['MySQL 8.4' => 'AS_MYSQL_URL', 'MySQL 9.7' => 'AS_MYSQL97_URL', 'MariaDB 11.4' => 'AS_MARIADB_URL'] as $name => $variable) {
            yield $name => [$variable];
        }
    }

    #[DataProvider('mysqlServers')]
    public function testTheVariantWithoutTheSingleColumnIndexesFixesTheTablesOnMySql(string $variable): void
    {
        [$manager, $tool, $metadata] = $this->freshSchema($variable);
        $connection                  = $manager->getConnection();
        $service                     = new SchemaSyncService($manager);

        try {
            $fresh = $service->getUpdateSchemaSql();
            $this->execute($connection, [
                'ALTER TABLE api_studio_folder DROP INDEX api_studio_idx_folder_parent_service, DROP INDEX IDX_A1E4B7ACED5CA9E6, ADD INDEX api_studio_idx_folder_service_parent (service_id, parent_id, sort_order)',
                'ALTER TABLE api_studio_request_history DROP INDEX api_studio_idx_history_actor_endpoint, DROP INDEX IDX_11E70A9F21AF7E36, ADD INDEX api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at)',
            ]);
            $this->execute($connection, self::UPGRADE_WITHOUT_SINGLE_INDEX);
            self::assertSame($fresh, $service->getUpdateSchemaSql());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->compositeFirstIndexes());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        } finally {
            $tool->dropSchema($metadata);
            $connection->close();
        }
    }

    /** The schema diff of a 1.29 schema (what `doctrine:migrations:diff` generates) makes the same change. */
    #[DataProvider('servers')]
    public function testTheSchemaDiffFixesA129Schema(?string $variable): void
    {
        [$manager, $tool, $metadata] = $this->freshSchema($variable);
        $connection                  = $manager->getConnection();
        $service                     = new SchemaSyncService($manager);

        try {
            $fresh = $service->getUpdateSchemaSql();
            $this->execute($connection, self::LAYOUT_129[$this->platform($connection)]);
            $this->execute($connection, array_values(array_diff($service->getUpdateSchemaSql(), $fresh)));
            self::assertSame($fresh, $service->getUpdateSchemaSql());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->compositeFirstIndexes());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        } finally {
            $tool->dropSchema($metadata);
            $connection->close();
        }
    }

    /**
     * A host that ran `history.scope: user` on 1.29 and is back on `endpoint`: the column and the actor index stay
     * (the schema diff lists them, as before), and after the documented drop the index adds nothing to that diff.
     */
    #[DataProvider('servers')]
    public function testDroppingTheHistoryIndexAfterAScopeSwitchLeavesNoDiffOfIt(?string $variable): void
    {
        [$manager, $tool, $metadata] = $this->freshSchema($variable, false);
        $connection                  = $manager->getConnection();
        $service                     = new SchemaSyncService($manager);
        $platform                    = $connection->getDatabasePlatform();
        $query                       = self::HAS_HISTORY_INDEX[match (true) {
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof SQLitePlatform        => 'sqlite',
            default                                    => 'postgresql',
        }];

        try {
            $this->execute($connection, [
                'ALTER TABLE api_studio_request_history ADD executed_by VARCHAR(64) DEFAULT NULL',
                'CREATE INDEX api_studio_idx_history_actor ON api_studio_request_history (executed_by, id)',
            ]);
            $switched = $service->getUpdateSchemaSql();
            $this->execute($connection, $this->platform($connection) === 'mysql' ? [
                'ALTER TABLE api_studio_request_history DROP INDEX IDX_11E70A9F21AF7E36, ADD INDEX api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at), ADD INDEX IDX_11E70A9F21AF7E36 (endpoint_id)',
            ] : [
                'CREATE INDEX api_studio_idx_history_endpoint_actor ON api_studio_request_history (endpoint_id, executed_by, executed_at)',
            ]);
            self::assertNotSame([], $connection->fetchAllAssociative($query));
            self::assertSame(
                $this->isMySql97($connection) ? ['api_studio_request_history(endpoint_id) -> api_studio_endpoint'] : [],
                (new ForeignKeyOrphanProbe($connection))->orphansAccepted(),
            );

            $this->execute($connection, self::DROP_AFTER_SCOPE_SWITCH[$this->platform($connection)]);
            self::assertSame([], $connection->fetchAllAssociative($query));
            self::assertSame($switched, $service->getUpdateSchemaSql());
            self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());

            if ($this->platform($connection) === 'mysql') {
                $this->execute($connection, [
                    'ALTER TABLE api_studio_request_history DROP INDEX IDX_11E70A9F21AF7E36, ADD INDEX api_studio_idx_history_endpoint_actor (endpoint_id, executed_by, executed_at)',
                    self::DROP_AFTER_SCOPE_SWITCH_WITHOUT_SINGLE_INDEX,
                ]);
                self::assertSame($switched, $service->getUpdateSchemaSql());
                self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
            }
        } finally {
            $tool->dropSchema($metadata);
            $connection->close();
        }
    }

    public function testEveryStatementIsInTheUpgradeGuide(): void
    {
        $guide = (string) file_get_contents(__DIR__ . '/../../docs/UPGRADING.md');
        foreach ([...self::UPGRADE['mysql'], ...self::UPGRADE['other'], ...self::UPGRADE_WITHOUT_SINGLE_INDEX, ...self::DROP_AFTER_SCOPE_SWITCH['mysql'], ...self::DROP_AFTER_SCOPE_SWITCH['other'], self::DROP_AFTER_SCOPE_SWITCH_WITHOUT_SINGLE_INDEX, ...array_values(self::HAS_HISTORY_INDEX), self::ORPHAN_FOLDERS, self::ORPHAN_HISTORY] as $sql) {
            self::assertTrue(str_contains($guide, $sql . ';'), $sql);
        }
    }

    /**
     * Every option on (folders, per-user history unless `$historyActor` is false, ...), fresh schema.
     *
     * @return array{0: EntityManager, 1: SchemaTool, 2: list<ClassMetadata<object>>}
     */
    private function freshSchema(?string $variable, bool $historyActor = true): array
    {
        $params = ['driver' => 'pdo_sqlite', 'memory' => true];
        if ($variable !== null) {
            $url = getenv($variable);
            if (!is_string($url) || $url === '') {
                self::markTestSkipped(sprintf('%s is not set.', $variable));
            }
            $params = (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url);
        }
        $connection = DriverManager::getConnection($params, $this->scopeConfiguration());
        $manager    = new EntityManager($connection, $this->scopeConfiguration(), new EventManager());
        $manager->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixSubscriber('api_studio_', true, $historyActor, true, true, true, true));
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $tool     = new SchemaTool($manager);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        return [$manager, $tool, $metadata];
    }

    /** The orphan check queries of the guide find a folder of no service and a run of no endpoint (checks off). */
    private function assertOrphanQueriesFindRowsOfNoParent(Connection $connection): void
    {
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if (!$mysql && !$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return; // PostgreSQL cannot write them without superuser settings
        }
        $connection->executeStatement($mysql ? 'SET FOREIGN_KEY_CHECKS = 0' : 'PRAGMA foreign_keys = OFF');
        $connection->insert('api_studio_folder', ['id' => 999, 'service_id' => 32000, 'name' => 'orphan', 'sort_order' => 0, 'auth_config' => '[]', 'headers' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'row_version' => 1]);
        $connection->insert('api_studio_request_history', ['id' => 999, 'endpoint_id' => 32000, 'request_method' => 'GET', 'request_url' => 'https://example.test', 'request_headers' => '[]', 'response_headers' => '[]', 'success' => false, 'executed_at' => '2026-01-01 00:00:00'], ['success' => Types::BOOLEAN]);
        $connection->executeStatement($mysql ? 'SET FOREIGN_KEY_CHECKS = 1' : 'PRAGMA foreign_keys = ON');

        self::assertEquals([['id' => 999, 'service_id' => 32000]], $connection->fetchAllAssociative(self::ORPHAN_FOLDERS));
        self::assertEquals([['id' => 999, 'endpoint_id' => 32000]], $connection->fetchAllAssociative(self::ORPHAN_HISTORY));
        $connection->executeStatement('DELETE FROM api_studio_request_history WHERE id = 999');
        $connection->executeStatement('DELETE FROM api_studio_folder WHERE id = 999');
    }

    /** @param list<string> $statements */
    private function execute(Connection $connection, array $statements): void
    {
        foreach ($statements as $sql) {
            $connection->executeStatement($sql);
        }
    }

    private function platform(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'mysql' : 'other';
    }

    /** MySQL 9.7 or later (not MariaDB): foreign keys checked in the SQL layer. */
    private function isMySql97(Connection $connection): bool
    {
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return false;
        }
        $version = (string) $connection->fetchOne('SELECT VERSION()');

        return !str_contains($version, 'MariaDB') && version_compare($version, '9.7', '>=');
    }
}
