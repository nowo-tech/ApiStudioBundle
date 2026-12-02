<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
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
use Throwable;

use function getenv;
use function hrtime;
use function is_string;
use function sort;
use function sprintf;
use function usleep;

/**
 * 1.26.0 on real servers (MySQL 8.4, MariaDB 11.4, PostgreSQL 16), audits ZHO-L1 and ZHO-I4:
 *
 * - while a tenant's create holds its locked serviceCount(), another tenant's service insert into a workspace whose id
 *   lies between the counted tenant's workspaces goes through at once (on MySQL / MariaDB the bundle's write unit runs
 *   at READ COMMITTED: no gap locks);
 * - two real counting writers (this process and counting-writer.php, both the bundle's seeder with a plan listener) in
 *   two workspaces of one tenant race for the last free place: one is created, the other is refused or fails with a
 *   lock conflict, never more services than the limit. On MySQL / MariaDB they lock the other's workspace row the
 *   other way round, so InnoDB picks a deadlock victim, which the seeder retries (its workspace left unchanged by the
 *   failed attempt) and then refuses.
 *
 * Runs only when AS_MYSQL_URL, AS_MARIADB_URL and AS_POSTGRES_URL are set (CI job "Databases", `make test-with-db`).
 */
final class ServiceLimitWritersTest extends TestCase
{
    use ScopeOrmTrait;

    private const LIMIT = 2;

    private Connection $connection;

    private ScopeManagerRegistry $registry;

    private ?SecondConnection $other = null;

    private string $url = '';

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
    public function testAnotherTenantsInsertNeverWaitsForTheCount(string $variable): void
    {
        $this->boot($variable);
        $alpha = $this->seeder()->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [new ServiceSeed('first', 'First', 'https://api.example.test')]));
        // Another tenant's workspace between the counted tenant's two.
        $gamma = $this->seeder()->seed(new WorkspaceSeed('gamma', 'Gamma', new ApiStudioTenant('organization', 'other'), null, null, [new ServiceSeed('g', 'G', 'https://api.example.test')]));
        $beta  = $this->seeder()->seed(new WorkspaceSeed('beta', 'Beta', $this->tenant(), null, null, [new ServiceSeed('b', 'B', 'https://api.example.test')]));
        self::assertTrue($alpha->workspaceId < $gamma->workspaceId && $gamma->workspaceId < $beta->workspaceId);

        $other = $this->other = new SecondConnection($this->url);
        self::assertSame('OK', $other->execute($this->postgres() ? "SET lock_timeout = '2s'" : 'SET SESSION innodb_lock_wait_timeout = 2'));
        $insert = null;
        $this->seeder(function (ApiServiceCreateCheckEvent $event) use ($other, $gamma, &$insert): void {
            $event->serviceCount();
            // The count's locks are held until this create commits: the other tenant's insert must not wait for them.
            $start  = hrtime(true);
            $result = $other->execute($this->insertServiceSql($gamma->workspaceId, 900003, 'other-late'));
            $insert = [$result, (hrtime(true) - $start) / 1e9];
        }, 10)->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [
            new ServiceSeed('first', 'First', 'https://api.example.test'),
            new ServiceSeed('second', 'Second', 'https://api.example.test'),
        ]));

        self::assertNotNull($insert);
        self::assertSame('OK', $insert[0], sprintf('The other tenant\'s insert waited %.2f s for the count\'s locks.', $insert[1]));
        self::assertLessThan(1.0, $insert[1]);
        self::assertSame(5, $this->services());
    }

    #[DataProvider('servers')]
    public function testTwoCountingWritersNeverExceedTheLimit(string $variable): void
    {
        $this->boot($variable);
        // One free place (limit 2): alpha stores one service, beta none.
        $this->seeder()->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [new ServiceSeed('first', 'First', 'https://api.example.test')]));
        $this->seeder()->seed(new WorkspaceSeed('beta', 'Beta', $this->tenant()));

        $writer  = $this->other = new SecondConnection($this->url, __DIR__ . '/Support/counting-writer.php');
        $started = false;
        try {
            $this->seeder(static function () use ($writer, &$started): void {
                if ($started) {
                    return;
                }
                $started = true;
                // This create holds alpha's row; the other one locks beta's row, then counts (waiting for alpha on
                // MySQL / MariaDB, which this count then waits for the other way round).
                $writer->command(sprintf('SEED organization acme beta other %d', self::LIMIT));
                self::assertSame('COUNTING', $writer->await());
                usleep(300_000);
            })->seed(new WorkspaceSeed('alpha', 'Alpha', $this->tenant(), null, null, [
                new ServiceSeed('first', 'First', 'https://api.example.test'),
                new ServiceSeed('second', 'Second', 'https://api.example.test'),
            ]));
            $mine = 'CREATED';
        } catch (ApiStudioLimitDeniedException $denied) {
            $mine = 'DENIED ' . $denied->reason;
        } catch (Throwable $failure) {
            $mine = 'FAILED ' . $failure::class;
        }
        $outcomes = [$mine, $writer->await()];
        sort($outcomes);

        self::assertSame('CREATED', $outcomes[0], 'One of the two creates takes the last place.');
        // The other one: refused, or (all its retries lost) a lock conflict the pages answer with 409.
        self::assertMatchesRegularExpression('/^(DENIED plan_limit|FAILED Nowo\\\\TransactionDoctrine\\\\WriteUnit\\\\ConcurrencyConflict)$/', $outcomes[1]);
        self::assertSame(self::LIMIT, $this->services());
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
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
        $this->connection->executeStatement($this->postgres() ? "SET lock_timeout = '15s'" : 'SET SESSION innodb_lock_wait_timeout = 15');
    }

    /**
     * @param (callable(ApiServiceCreateCheckEvent): void)|null $before called first in the plan listener (refuses above `$limit`)
     */
    private function seeder(?callable $before = null, int $limit = self::LIMIT): WorkspaceSeeder
    {
        $guard = null;
        if ($before !== null) {
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static function (ApiServiceCreateCheckEvent $event) use ($before, $limit): void {
                $before($event);
                if ($event->serviceCount() + $event->count > $limit) {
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

    private function postgres(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    private function insertServiceSql(int $workspaceId, int $id, string $slug): string
    {
        return sprintf(
            "INSERT INTO api_studio_service (id, workspace_id, name, slug, base_url, protocol, auth_type, auth_config, default_headers, enabled, created_at, updated_at) VALUES (%d, %d, 'Other', '%s', 'https://other.example.test', 'rest', 'none', '[]', '[]', %s, '2026-12-02 00:00:00', '2026-12-02 00:00:00')",
            $id,
            $workspaceId,
            $slug,
            $this->postgres() ? 'true' : '1',
        );
    }

    private function services(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_service');
    }
}
