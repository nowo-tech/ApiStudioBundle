<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Doctrine\TablePrefixSubscriber;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_values;
use function dirname;
use function explode;
use function extension_loaded;
use function file_get_contents;
use function implode;
use function preg_match;
use function rtrim;
use function sort;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * 1.27.0 `runner.enabled`: the assertion, run and run result tables are mapped only when it is on (the 1.26 schema
 * otherwise), the schema diff is idempotent, and the reference DDL of UPGRADING "To 1.27.0" is exactly what Doctrine
 * generates for MySQL 8.4, MariaDB 11.4 and PostgreSQL 16.
 */
final class RunnerSchemaTest extends TestCase
{
    public function testRunnerOffKeepsThe126Schema(): void
    {
        $em  = $this->entityManager(false, ['driver' => 'pdo_sqlite', 'memory' => true]);
        $sql = implode("\n", (new SchemaTool($em))->getCreateSchemaSql($em->getMetadataFactory()->getAllMetadata()));

        self::assertDoesNotMatchRegularExpression('/api_studio_(assertion|run|run_result)\b/', $sql);
        foreach ([ApiAssertion::class, ApiRun::class, ApiRunResult::class] as $class) {
            self::assertTrue($em->getClassMetadata($class)->isMappedSuperclass, $class);
        }
    }

    public function testSchemaDiffIsIdempotentWithTheRunnerOn(): void
    {
        $em       = $this->entityManager(true, ['driver' => 'pdo_sqlite', 'memory' => true]);
        $tool     = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->createSchema($metadata);

        self::assertSame([], $tool->getUpdateSchemaSql($metadata));
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('platforms')]
    public function testUpgradingDdlMatchesTheMapping(string $heading, array $params): void
    {
        $sql = [];
        foreach ([false, true] as $runner) {
            $em    = $this->entityManager($runner, $params);
            $tool  = new SchemaTool($em);
            $all   = $em->getMetadataFactory()->getAllMetadata();
            $sql[] = $heading === 'PostgreSQL 16'
                // Without a server to ask its current schema: the same schema, rendered for PostgreSQL.
                ? $tool->getSchemaFromMetadata($all)->toSql(new PostgreSQLPlatform())
                : $tool->getCreateSchemaSql($all);
        }
        $new = array_values(array_diff($sql[1], $sql[0]));

        $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');
        self::assertSame(1, preg_match('/## To 1\.27\.0\n(.*?)\n## To 1\.26\.0/s', $upgrading, $section));
        self::assertSame(1, preg_match('/```sql\n-- ' . $heading . '\n(.*?)\n```/s', $section[1], $block), $heading);
        // Same statements (Doctrine's order follows the metadata load order).
        $documented = explode(";\n", rtrim($block[1], ';'));
        sort($documented);
        sort($new);
        self::assertSame($new, $documented, 'UPGRADING "To 1.27.0" DDL (' . $heading . ') differs from the mapping.');
        // Three tables and four foreign keys (PostgreSQL: plus nine separate CREATE INDEX).
        self::assertCount($heading === 'PostgreSQL 16' ? 16 : 7, $new);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function platforms(): iterable
    {
        yield 'mysql' => ['MySQL 8.4', ['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0', 'host' => 'localhost.invalid']];
        yield 'mariadb' => ['MariaDB 11.4', ['driver' => 'pdo_mysql', 'serverVersion' => '11.4.2-MariaDB', 'host' => 'localhost.invalid']];
        yield 'postgresql' => ['PostgreSQL 16', ['driver' => 'pdo_sqlite', 'memory' => true]];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function entityManager(bool $runner, array $params): EntityManager
    {
        if (($params['driver'] ?? '') === 'pdo_sqlite' && !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required.');
        }

        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 3) . '/src/Entity'], true, sys_get_temp_dir() . '/nowo_api_studio_test_proxies');
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        }

        /** @var array{driver: 'pdo_sqlite'} $params */
        $em = new EntityManager(DriverManager::getConnection($params, $config), $config);
        $em->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixSubscriber('api_studio_', runner: $runner));

        return $em;
    }
}
