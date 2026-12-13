<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Assertion\AssertionEvaluator;
use Nowo\ApiStudioBundle\Assertion\EndpointAssertions;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Privacy\DoctrineApiStudioPersonalData;
use Nowo\ApiStudioBundle\Repository\ApiAssertionRepository;
use Nowo\ApiStudioBundle\Repository\ApiFolderRepository;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Nowo\ApiStudioBundle\Runner\RunRetention;
use Nowo\ApiStudioBundle\Security\ExecutionUrlValidator;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\ExecutionRecorder;
use Nowo\ApiStudioBundle\Service\HistorySanitizer;
use Nowo\ApiStudioBundle\Service\RequestExecutor;
use Nowo\ApiStudioBundle\Service\VariableResolver;
use Nowo\ApiStudioBundle\Tests\Database\Support\SecondConnection;
use Nowo\ApiStudioBundle\Tests\Support\PrivacyOrmTrait;
use Nowo\ApiStudioBundle\Tests\Support\ScopeManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\MockHttpClient;

use function array_column;
use function array_map;
use function getenv;
use function is_string;
use function sprintf;

/**
 * 1.28.0 (audit ZIC-7, REQ-RUNTIME-003) the collection runner on real servers (MySQL 8.4, MariaDB 11.4,
 * PostgreSQL 16):
 *
 * - the assertion limit per endpoint: a save that waits on the endpoint row lock counts the assertion the other save
 *   committed meanwhile (the create route's lock, count and insert);
 * - `runner.max_concurrent_runs`: a start that waits on the workspace row lock counts the running run the other start
 *   committed meanwhile and is refused, nothing written;
 * - the run purge deletes old runs by primary key and never waits for a live run writing its rows;
 * - the GDPR erasure and export of `started_by` are byte-exact (binary NO PAD column).
 *
 * Runs only when AS_MYSQL_URL, AS_MARIADB_URL and AS_POSTGRES_URL are set (CI job "Databases", `make test-with-db`).
 */
final class RunnerDatabaseTest extends TestCase
{
    use PrivacyOrmTrait;

    private const OLD = '2001-01-01 00:00:00';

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
        if (isset($this->registry)) {
            $em = $this->privacyEntityManager($this->registry);
            (new SchemaTool($em))->dropSchema($em->getMetadataFactory()->getAllMetadata());
        }
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    #[DataProvider('servers')]
    public function testTheAssertionLimitCountsWhatTheOtherSaveCommitted(string $variable): void
    {
        $endpoint = $this->boot($variable);
        $em       = $this->em();

        // The other save holds the endpoint row (a no-op update), adds the last allowed assertion, commits in 700 ms.
        $other = $this->other();
        self::assertSame('OK', $other->execute($this->begin()));
        self::assertSame('OK', $other->execute(sprintf('UPDATE api_studio_endpoint SET sort_order = sort_order WHERE id = %d', (int) $endpoint->getId())));
        self::assertSame('OK', $other->execute(sprintf("INSERT INTO api_studio_assertion (id, endpoint_id, type, target, comparator, expected, enabled, sort_order, row_version) VALUES (900001, %d, 'status', NULL, 'equals', '200', %s, 0, 1)", (int) $endpoint->getId(), $this->sqlTrue())));
        $other->sleep(700);
        $other->send('COMMIT');

        // This save: the create route's sequence (limit 1) — the lock waits for the commit, the count sees it.
        $this->connection->beginTransaction();
        $em->lock($endpoint, LockMode::PESSIMISTIC_WRITE);
        $count = (new ApiAssertionRepository($this->registry))->countByEndpoint($endpoint);
        $this->connection->rollBack();
        self::assertSame('OK', $other->await());
        self::assertSame('OK', $other->await());

        self::assertSame(1, $count, 'the limit of 1 refuses this save');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_assertion'));
        $this->assertUsable();
    }

    #[DataProvider('servers')]
    public function testTwoStartsRacingForTheLastRunningPlaceNeverPassTheLimit(string $variable): void
    {
        $endpoint = $this->boot($variable);
        $service  = $endpoint->getService();
        self::assertInstanceOf(ApiService::class, $service);
        $workspace = $service->getWorkspace();
        self::assertInstanceOf(ApiWorkspace::class, $workspace);

        // The other start holds the workspace row (a no-op update), inserts its running run, commits in 700 ms.
        $other = $this->other();
        self::assertSame('OK', $other->execute($this->begin()));
        self::assertSame('OK', $other->execute(sprintf('UPDATE api_studio_workspace SET enabled = enabled WHERE id = %d', (int) $workspace->getId())));
        self::assertSame('OK', $other->execute($this->insertRunSql(900001, (int) $workspace->getId(), 'u:ana', (new DateTimeImmutable())->format('Y-m-d H:i:s'))));
        $other->sleep(700);
        $other->send('COMMIT');

        $em = $this->em();
        $em->clear();
        $service = $em->find(ApiService::class, $service->getId());
        self::assertInstanceOf(ApiService::class, $service);
        try {
            $this->runner()->run(new RunPlan(service: $service, folder: null, environment: null, iterations: 1, bail: false, source: ApiRun::SOURCE_CLI, actorId: 'u:ana'));
            self::fail('The start that waited must count the committed running run and be refused.');
        } catch (RunRefusedException $refused) {
            self::assertSame(RunRefusedException::TOO_MANY_RUNNING, $refused->reason);
        }
        self::assertSame('OK', $other->await());
        self::assertSame('OK', $other->await());

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_run'), 'nothing of the refused start was written');
        self::assertTrue($em->isOpen());
        $this->assertUsable();
    }

    #[DataProvider('servers')]
    public function testThePurgeNeverWaitsForALiveRun(string $variable): void
    {
        $endpoint  = $this->boot($variable);
        $workspace = $endpoint->getService()?->getWorkspace();
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        $em = $this->em();
        for ($i = 0; $i < 12; ++$i) {
            $run = new ApiRun($workspace, 'Old', ApiRun::SOURCE_CLI, 1);
            $em->persist($run);
            $em->persist(new ApiRunResult($run, 1, 1, $endpoint->getId(), 'List orders', 'GET', ApiRunResult::OUTCOME_PASSED));
        }
        $em->flush();
        $em->clear();
        $this->connection->executeStatement(sprintf("UPDATE api_studio_run SET started_at = '%s'", self::OLD));

        // A live run writes its row and its first result and keeps the transaction open past the purge.
        $now   = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $other = $this->other();
        self::assertSame('OK', $other->execute($this->begin()));
        self::assertSame('OK', $other->execute($this->insertRunSql(900001, (int) $workspace->getId(), 'u:ana', $now)));
        self::assertSame('OK', $other->execute(sprintf("INSERT INTO api_studio_run_result (id, run_id, seq_no, iteration, endpoint_id, endpoint_name, method, outcome, duration_ms, assertions) VALUES (900001, 900001, 1, 1, %d, 'List orders', 'GET', 'passed', 3, '[]')", (int) $endpoint->getId())));
        $this->shortLockWait();

        $result = (new RunRetention($this->privacyResolver($this->registry), 30, 5, null, true))->purge();

        self::assertSame(['deleted' => 12, 'batches' => 3, 'complete' => true], $result);
        self::assertSame('OK', $other->execute('COMMIT'));
        self::assertSame([900001], array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM api_studio_run')));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_run_result'));
        $this->assertUsable();
    }

    #[DataProvider('servers')]
    public function testRunErasureAndExportAreByteExact(string $variable): void
    {
        $endpoint  = $this->boot($variable);
        $workspace = $endpoint->getService()?->getWorkspace();
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        $em = $this->em();
        foreach (['u:UserA', 'u:usera', 'u:UserA ', 'u:josé', 'u:jose'] as $actor) {
            $em->persist((new ApiRun($workspace, 'Run ' . $actor, ApiRun::SOURCE_UI, 1))->setStartedBy($actor));
        }
        $em->flush();
        $ports = new DoctrineApiStudioPersonalData($this->privacyResolver($this->registry), new HistorySanitizer(), 'api_studio_', null, 10);

        self::assertSame(['Run u:usera'], array_column($ports->export('u:usera')->runs, 'target'));
        self::assertSame(['Run u:josé'], array_column($ports->export('u:josé')->runs, 'target'));
        self::assertSame(1, $ports->erase('u:UserA')->runsAnonymised);
        self::assertSame(1, $ports->erase('u:josé')->runsAnonymised);

        self::assertEqualsCanonicalizing(['u:usera', 'u:UserA ', 'u:jose'], $this->connection->fetchFirstColumn('SELECT started_by FROM api_studio_run WHERE started_by IS NOT NULL'));
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_studio_run'), 'runs keep their counts; only the actor goes');
        $this->assertUsable();
    }

    #[DataProvider('servers')]
    public function testAnAbortedRunIsFinishedThroughTheConnectionOnceTheManagerClosed(string $variable): void
    {
        // Audit ZIH-5: the types of the finishing UPDATE (enum string, counts, immutable date) on each engine.
        $endpoint  = $this->boot($variable);
        $workspace = $endpoint->getService()?->getWorkspace();
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        $em       = $this->em();
        $running  = new ApiRun($workspace, 'Running', ApiRun::SOURCE_CLI, 1);
        $finished = new ApiRun($workspace, 'Finished', ApiRun::SOURCE_CLI, 1);
        $em->persist($running);
        $em->persist($finished);
        $em->flush();
        $finished->finish(RunStatus::Passed, 1, 1, 0, 0, 0);
        $em->flush();
        $em->close();

        $runner = $this->runner();
        $method = new ReflectionMethod(CollectionRunner::class, 'finishClosed');
        foreach ([$running, $finished] as $run) {
            $run->finish(RunStatus::Failed, 3, 1, 2, 4, 5, CollectionRunner::CODE_ABORTED);
            $method->invoke($runner, $run);
        }

        $rows = $this->connection->fetchAllAssociative('SELECT target_name, status, request_count, passed_count, failed_count, assertions_passed, assertions_failed, denied_code, finished_at FROM api_studio_run ORDER BY id');
        self::assertSame(['Running', 'failed', 3, 1, 2, 4, 5, 'aborted'], [$rows[0]['target_name'], $rows[0]['status'], (int) $rows[0]['request_count'], (int) $rows[0]['passed_count'], (int) $rows[0]['failed_count'], (int) $rows[0]['assertions_passed'], (int) $rows[0]['assertions_failed'], $rows[0]['denied_code']]);
        self::assertNotNull($rows[0]['finished_at']);
        self::assertSame(['Finished', 'passed', 1, null], [$rows[1]['target_name'], $rows[1]['status'], (int) $rows[1]['request_count'], $rows[1]['denied_code']], 'a row another process finished keeps its answer');
    }

    private function boot(string $variable): ApiEndpoint
    {
        $url = getenv($variable);
        if (!is_string($url) || $url === '') {
            self::markTestSkipped(sprintf('%s is not set.', $variable));
        }

        $this->url        = $url;
        $parser           = new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']);
        $this->connection = DriverManager::getConnection($parser->parse($url), $this->privacyConfiguration());
        $this->registry   = $this->privacyRegistry($this->connection, runner: true);
        // Bounded waits: a test that blocks fails within seconds instead of hanging the job.
        $this->connection->executeStatement($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '15s'" : 'SET SESSION innodb_lock_wait_timeout = 15');

        return $this->seedEndpoint($this->em())[1];
    }

    private function em(): EntityManagerInterface
    {
        return $this->privacyEntityManager($this->registry);
    }

    private function runner(): CollectionRunner
    {
        $em = $this->em();

        return new CollectionRunner(
            $em,
            new RequestExecutor(new MockHttpClient(), new VariableResolver(), new ExecutionUrlValidator([]), 5),
            new ExecutionRecorder(new HistorySanitizer(), $em),
            new EndpointAssertions(new ApiAssertionRepository($this->registry), new AssertionEvaluator()),
            new ApiStudioLimitGuard(),
            new ApiFolderRepository($this->registry),
            enabled: true,
            maxConcurrentRuns: 1,
        );
    }

    private function shortLockWait(): void
    {
        $this->connection->executeStatement($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    }

    private function other(): SecondConnection
    {
        return $this->other = new SecondConnection($this->url);
    }

    private function begin(): string
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'BEGIN' : 'START TRANSACTION';
    }

    private function sqlTrue(): string
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'true' : '1';
    }

    /**
     * A running run row (explicit id: with DBAL 3 the ORM maps ids to a sequence on PostgreSQL).
     */
    private function insertRunSql(int $id, int $workspaceId, string $actor, string $startedAt): string
    {
        return sprintf(
            "INSERT INTO api_studio_run (id, workspace_id, target_name, started_by, source, status, iterations, request_count, passed_count, failed_count, assertions_passed, assertions_failed, started_at) VALUES (%d, %d, 'Live', '%s', 'cli', '%s', 1, 0, 0, 0, 0, 0, '%s')",
            $id,
            $workspaceId,
            $actor,
            RunStatus::Running->value,
            $startedAt,
        );
    }

    private function assertUsable(): void
    {
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT 1'));
        self::assertTrue($this->em()->isOpen());
    }
}
