<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Database;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Doctrine\TablePrefixSubscriber;
use Nowo\ApiStudioBundle\Tests\Support\ForeignKeyOrphanProbe;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function count;
use function getenv;
use function implode;
use function is_string;
use function sprintf;

/**
 * 1.30: every foreign key of a fresh schema refuses a row that points at a missing parent while the row's nullable
 * columns are NULL. MySQL 9.7 (`innodb_native_foreign_keys=OFF`) skipped that check when the first index led by the
 * foreign key column was composite and the row had NULL in a later column of it: `folder.service_id`, first index
 * `idx_folder_service_parent (service_id, parent_id, sort_order)`, accepted a top-level folder of no service, and
 * `request_history.endpoint_id` (`idx_history_endpoint_actor`, `history.scope: user`) a run of no endpoint. With every
 * optional table and column off, and on. SQLite always; MySQL 8.4 and 9.7, MariaDB 11.4 and PostgreSQL 16 when their
 * AS_*_URL are set (CI job "Databases", `make test-with-db`, which fail on a skipped test). On MySQL and MariaDB the
 * server's own key order is checked as well.
 */
#[CoversNothing]
final class ForeignKeyIndexOrderTest extends TestCase
{
    use ScopeOrmTrait;

    /** @return iterable<string, array{string|null, bool}> */
    public static function servers(): iterable
    {
        foreach (['SQLite' => null, 'MySQL 8.4' => 'AS_MYSQL_URL', 'MySQL 9.7' => 'AS_MYSQL97_URL', 'MariaDB 11.4' => 'AS_MARIADB_URL', 'PostgreSQL 16' => 'AS_POSTGRES_URL'] as $name => $variable) {
            yield $name . ', options off' => [$variable, false];
            yield $name . ', every option on' => [$variable, true];
        }
    }

    #[DataProvider('servers')]
    public function testEveryForeignKeyRefusesAMissingParent(?string $variable, bool $options): void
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
        $manager->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixSubscriber('api_studio_', $options, $options, $options, $options, $options, $options));
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $tool     = new SchemaTool($manager);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        try {
            $probe = new ForeignKeyOrphanProbe($connection);
            self::assertGreaterThanOrEqual($options ? 17 : 9, count($probe->foreignKeys()), implode("\n", $probe->foreignKeys()));
            self::assertSame([], $probe->compositeFirstIndexes());
            self::assertSame([], $probe->orphansAccepted());
        } finally {
            $tool->dropSchema($metadata);
            $connection->close();
        }
    }
}
