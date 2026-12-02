<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\TenantServiceCounter;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Seed\ServiceSeed;
use Nowo\ApiStudioBundle\Seed\WorkspaceSeed;
use Nowo\ApiStudioBundle\Seed\WorkspaceSeeder;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Database\Support\SecondConnection;
use Nowo\ApiStudioBundle\Tests\Support\ScopeManagerRegistry;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function getenv;
use function is_string;
use function sprintf;

/**
 * 1.26.0 (Beacon Q4) on real servers (MySQL 8.4, MariaDB 11.4, PostgreSQL 16): ApiServiceCreateCheckEvent::serviceCount()
 * is locked per tenant inside the write unit, so two creates in one tenant racing for the last free place never exceed
 * the limit. The other create runs in a second session that holds its own workspace row (and, on PostgreSQL, the
 * counter's advisory lock of the tenant), adds a service to that other workspace of the tenant and commits while this
 * create's serviceCount() waits for it: the count then includes it and the listener refuses. Runs only when
 * AS_MYSQL_URL, AS_MARIADB_URL and AS_POSTGRES_URL are set (CI job "Databases", `make test-with-db`).
 */
final class ServiceLimitRaceTest extends TestCase
{
    use ScopeOrmTrait;

    private const NOW = '2026-12-02 00:00:00';

    private const LIMIT = 2;

    private Connection $connection;

    private ScopeManagerRegistry $registry;

    private ?SecondConnection $other = null;

    private string $url = '';

    /** @var list<int> serviceCount() seen by each check */
    private array $counts = [];

    /**
     * @return iterable<string, array{string}>
     */
    public static function servers(): iterable
    {
        yield 'MySQL 8.4' => ['AS_MYSQL_URL'];
        yield 'MariaDB 11.4' => ['AS_MARIADB_URL'];
        yield 'PostgreSQL 16' => ['AS_POSTGRES_URL'];
    }

    protected function tearDown(): void
    {
        $this->other?->close();
        $this->other = null;
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    #[DataProvider('servers')]
    public function testTwoCreatesRacingForTheLastPlaceNeverExceedTheLimit(string $variable): void
    {
        $this->boot($variable);
        // The tenant stores one service (limit 2): one free place.
        $this->seeder()->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [new ServiceSeed('first', 'First', 'https://api.example.test')]));
        $beta = $this->seeder()->seed(new WorkspaceSeed('beta', 'Beta', $this->tenant()));

        // The other create: holds the per-tenant lock, takes the last place in workspace beta, commits in 700 ms.
        $other = $this->other();
        self::assertSame('OK', $other->execute($this->begin()));
        self::assertSame('OK', $other->execute($this->tenantLockSql($beta->workspaceId)));
        self::assertSame('OK', $other->execute($this->insertServiceSql($beta->workspaceId)));
        $other->sleep(700);
        $other->send('COMMIT');

        try {
            $this->seeder(true)->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [
                new ServiceSeed('first', 'First', 'https://api.example.test'),
                new ServiceSeed('second', 'Second', 'https://api.example.test'),
            ]));
            self::fail('The create that waited must count the committed service and be refused.');
        } catch (ApiStudioLimitDeniedException $denied) {
            self::assertSame('plan_limit', $denied->reason);
        }
        self::assertSame('OK', $other->await());
        self::assertSame('OK', $other->await());

        self::assertSame([2], $this->counts);
        self::assertSame(self::LIMIT, $this->services());
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    #[DataProvider('servers')]
    public function testACreateWithinTheLimitIsAllowedAndCounted(string $variable): void
    {
        $this->boot($variable);
        $this->seeder()->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [new ServiceSeed('first', 'First', 'https://api.example.test')]));
        // Another tenant's services never count.
        $this->seeder()->seed(new WorkspaceSeed('alpha', 'Alpha', new ApiStudioTenant('organization', 'other'), null, null, [
            new ServiceSeed('a', 'A', 'https://api.example.test'),
            new ServiceSeed('b', 'B', 'https://api.example.test'),
        ]));

        $this->seeder(true)->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [
            new ServiceSeed('first', 'First', 'https://api.example.test'),
            new ServiceSeed('second', 'Second', 'https://api.example.test'),
        ]));

        self::assertSame([1], $this->counts);
        self::assertSame(4, $this->services());
    }

    private function boot(string $variable): void
    {
        $url = getenv($variable);
        if (!is_string($url) || $url === '') {
            self::markTestSkipped(sprintf('%s is not set.', $variable));
        }

        $this->url        = $url;
        $parser           = new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']);
        $this->connection = DriverManager::getConnection($parser->parse($url), $this->scopeConfiguration());
        $this->registry   = new ScopeManagerRegistry($this->connection, fn (Connection $connection): EntityManagerInterface => $this->scopeManager($connection));
        $this->createScopeSchema($this->scopeEntityManager($this->registry));
        // Bounded waits: a test that blocks fails within seconds instead of hanging the job.
        $this->connection->executeStatement($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '15s'" : 'SET SESSION innodb_lock_wait_timeout = 15');
    }

    private function other(): SecondConnection
    {
        return $this->other = new SecondConnection($this->url);
    }

    /**
     * @param bool $limited with the plan listener: refuses when the tenant's services plus the new ones exceed LIMIT
     */
    private function seeder(bool $limited = false): WorkspaceSeeder
    {
        $guard = null;
        if ($limited) {
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(ApiServiceCreateCheckEvent::class, function (ApiServiceCreateCheckEvent $event): void {
                $this->counts[] = $event->serviceCount();
                if ($event->serviceCount() + $event->count > self::LIMIT) {
                    $event->deny('plan_limit');
                }
            });
            $guard = new ApiStudioLimitGuard($dispatcher);
        }

        return new WorkspaceSeeder($this->registry, null, true, true, false, backoffMicroseconds: 1000, limits: $guard);
    }

    private function tenant(): ApiStudioTenant
    {
        return new ApiStudioTenant('organization', 'acme');
    }

    private function begin(): string
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'BEGIN' : 'START TRANSACTION';
    }

    /**
     * What the other create holds until its commit (no result set: the helper runs statements only): the row of its own
     * workspace (its write unit's lock), plus on PostgreSQL the counter's advisory lock of the tenant. On MySQL /
     * MariaDB only this create's counter (locking the tenant's workspace rows) makes it wait.
     */
    private function tenantLockSql(int $workspaceId): string
    {
        $row = sprintf('UPDATE api_studio_workspace SET enabled = enabled WHERE id = %d', $workspaceId);
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return sprintf("DO \$\$ BEGIN PERFORM pg_advisory_xact_lock(hashtextextended('%s', 0)); %s; END \$\$", TenantServiceCounter::LOCK_PREFIX . $this->tenant()->key(), $row);
        }

        return $row;
    }

    private function insertServiceSql(int $workspaceId): string
    {
        return sprintf(
            "INSERT INTO api_studio_service (id, workspace_id, name, slug, base_url, protocol, auth_type, auth_config, default_headers, enabled, created_at, updated_at) VALUES (900002, %d, 'Other', 'other', 'https://other.example.test', 'rest', 'none', '[]', '[]', %s, '%s', '%s')",
            $workspaceId,
            $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'true' : '1',
            self::NOW,
            self::NOW,
        );
    }

    private function services(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_service');
    }
}
