<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Integration\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\NewWorkspaceImportUnit;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceSlugExhaustedException;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceSlugRaceException;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_repeat;
use function strlen;

/**
 * 1.29: the import without a workspace is one write unit (SQLite, tenancy and scopes mapped): the workspace gets a free
 * slug of its tenant and scope, creation and import commit together, and any failure leaves no row and no pending
 * entity of the unit in the (never cleared) entity manager.
 */
final class NewWorkspaceImportUnitTest extends TestCase
{
    use ScopeOrmTrait;

    private EntityManagerInterface $manager;

    private ApiStudioTenant $tenant;

    protected function setUp(): void
    {
        $this->manager = $this->scopeEntityManager($this->sqliteScopeRegistry());
        $this->tenant  = new ApiStudioTenant('org', 'acme');
    }

    public function testCreationAndImportCommitTogether(): void
    {
        $workspace = $this->workspace('Billing API');
        $created   = 0;

        $result = NewWorkspaceImportUnit::run($this->manager, $workspace, static function () use (&$created): void {
            ++$created;
        }, function () use ($workspace): string {
            $service = (new ApiService('Billing', 'billing'))->setWorkspace($workspace);
            $this->manager->persist($service);

            return $service->getSlug();
        });

        self::assertSame('billing', $result);
        self::assertSame(1, $created);
        self::assertSame('billing_api', $workspace->getSlug());
        self::assertSame(0, $this->manager->getConnection()->getTransactionNestingLevel());
        self::assertSame(1, (int) $this->manager->getConnection()->fetchOne("SELECT COUNT(*) FROM api_studio_service WHERE slug = 'billing'"));
    }

    public function testTheSlugIsFreeWithinTheTenantAndScopeOnly(): void
    {
        $scope = WorkspaceScope::fromStored('project:7');
        foreach ([[$this->tenant, $scope, 'billing_api'], [$this->tenant, $scope, 'billing_api_2'], [$this->tenant, null, 'billing_api'], [new ApiStudioTenant('org', 'beta'), $scope, 'billing_api']] as [$tenant, $inScope, $slug]) {
            $this->manager->persist((new ApiWorkspace('Taken', $slug))->assignTenant($tenant)->assignScope($inScope));
        }
        // A look-alike that only matches the LIKE wildcard.
        $this->manager->persist((new ApiWorkspace('Other', 'billing_apix3'))->assignTenant($this->tenant)->assignScope($scope));
        $this->manager->flush();

        self::assertSame('billing_api_3', NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace('Billing API')->assignScope($scope)));
        self::assertSame('billing_api_2', NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace('Billing API')));
        self::assertSame('fresh', NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace('Fresh')));
        self::assertSame('imported_api', NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace('✓ ✓')));
        self::assertSame(118, strlen(NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace(str_repeat('a', 200)))));
    }

    public function testAFailureLeavesNoRowAndNoPendingEntity(): void
    {
        $existing = (new ApiWorkspace('Existing', 'existing'))->assignTenant($this->tenant);
        $this->manager->persist($existing);
        $this->manager->flush();

        $workspace = $this->workspace('Broken');
        $service   = (new ApiService('Half', 'half'))->setWorkspace($workspace);
        $failure   = new RuntimeException('Broken file.');

        $caught = null;
        try {
            NewWorkspaceImportUnit::run($this->manager, $workspace, static function (): void {
            }, function () use ($service, $failure): void {
                $this->manager->persist($service);

                throw $failure;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        self::assertSame($failure, $caught);

        $connection = $this->manager->getConnection();
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_workspace'));
        self::assertFalse($this->manager->contains($workspace));
        self::assertFalse($this->manager->contains($service));
        // What the manager held before stays managed, and a later flush writes nothing of the failed unit.
        self::assertTrue($this->manager->contains($existing));
        $this->manager->flush();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_workspace'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_service'));
    }

    public function testAFlushRefusedByTheSlugIndexIsReportedAsASlugRace(): void
    {
        // Another writer inserts the same (tenant, scope, slug) between the unit's slug read and its insert.
        $manager = new class($this->manager) extends EntityManagerDecorator {
            public function flush(): void
            {
                $this->wrapped->getConnection()->executeStatement("INSERT INTO api_studio_workspace (name, slug, enabled, row_version, created_at, updated_at, tenant_type, tenant_id, host_scope) VALUES ('Rival', 'billing_api', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', 'org', 'acme', '')");
                parent::flush();
            }
        };
        $workspace = $this->workspace('Billing API');

        try {
            NewWorkspaceImportUnit::run($manager, $workspace, static function (): void {
                self::fail('Never reached.');
            }, static fn (): null => null, true);
            self::fail('The slug race is reported.');
        } catch (WorkspaceSlugRaceException $e) {
            self::assertStringContainsString('same slug', $e->getMessage());
            self::assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }
        self::assertSame(0, $this->manager->getConnection()->getTransactionNestingLevel());
        // Rolled back with the unit: the rival's insert ran inside the same transaction.
        self::assertSame(0, (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM api_studio_workspace'));
    }

    public function testTheSlugIsFoundAmongExactCandidatesBeyondTheFirstBatchesAndExhaustionIsReported(): void
    {
        // Audit ZKZ-L-1: more taken slugs than one query reads; then every candidate taken.
        $this->takeSlugs(2, 1500);
        $this->takeSlugs(1, 1);
        self::assertSame('imported_api_1501', NewWorkspaceImportUnit::freeSlug($this->manager, $this->workspace('✓ ✓')));

        $this->takeSlugs(1501, NewWorkspaceImportUnit::MAX_SLUG_CANDIDATES);
        $workspace = $this->workspace('✓ ✓');
        $caught    = null;
        try {
            NewWorkspaceImportUnit::run($this->manager, $workspace, static function (): void {
                self::fail('Never reached.');
            }, static fn (): null => null);
        } catch (WorkspaceSlugExhaustedException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(WorkspaceSlugExhaustedException::class, $caught);
        self::assertStringContainsString('taken', $caught->getMessage());
        self::assertSame(0, $this->manager->getConnection()->getTransactionNestingLevel());
        self::assertFalse($this->manager->contains($workspace));
        // A taken slug of another tenant does not count.
        self::assertSame('imported_api', NewWorkspaceImportUnit::freeSlug($this->manager, (new ApiWorkspace('✓ ✓', ''))->assignTenant(new ApiStudioTenant('org', 'beta'))));
    }

    public function testAnotherUniqueViolationAtTheFirstFlushIsRethrownAsItIs(): void
    {
        // Audit ZKZ-L-2: a unique index that is not the workspace's slug index is not a slug race.
        $manager = new class($this->manager) extends EntityManagerDecorator {
            public function flush(): void
            {
                $connection = $this->wrapped->getConnection();
                $connection->executeStatement('CREATE TABLE side_codes (code VARCHAR(8) NOT NULL UNIQUE)');
                $connection->executeStatement("INSERT INTO side_codes (code) VALUES ('a')");
                $connection->executeStatement("INSERT INTO side_codes (code) VALUES ('a')");
                parent::flush();
            }
        };
        $workspace = $this->workspace('Billing API');

        $caught = null;
        try {
            NewWorkspaceImportUnit::run($manager, $workspace, static function (): void {
                self::fail('Never reached.');
            }, static fn (): null => null);
        } catch (UniqueConstraintViolationException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(UniqueConstraintViolationException::class, $caught);
        self::assertSame(0, $this->manager->getConnection()->getTransactionNestingLevel());
        self::assertFalse($this->manager->contains($workspace));
        self::assertSame(0, (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM api_studio_workspace'));
    }

    public function testARollbackThatFailsClosesTheConnectionAndTheFailureIsRethrown(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnOnConsecutiveCalls(0, 1);
        $connection->method('rollBack')->willThrowException(new RuntimeException('Savepoint gone.'));
        $connection->expects(self::once())->method('close');
        $manager = new class($this->manager, $connection) extends EntityManagerDecorator {
            public function __construct(EntityManagerInterface $wrapped, private readonly Connection $spy)
            {
                parent::__construct($wrapped);
            }

            public function getConnection(): Connection
            {
                return $this->spy;
            }

            public function contains(object $object): bool
            {
                throw new RuntimeException('Closed.');
            }
        };
        $failure = new RuntimeException('Deadlock.');

        try {
            NewWorkspaceImportUnit::run($manager, $this->workspace('Billing API'), static function () use ($failure): void {
                throw $failure;
            }, static fn (): null => null);
            self::fail('The failure is rethrown.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    /**
     * Takes `imported_api` (1) or `imported_api_<n>` for `$from` … `$to` in the test tenant, unscoped.
     */
    private function takeSlugs(int $from, int $to): void
    {
        $this->manager->getConnection()->executeStatement(
            'WITH RECURSIVE n(i) AS (SELECT ' . $from . ' UNION ALL SELECT i + 1 FROM n WHERE i < ' . $to . ') '
            . 'INSERT INTO api_studio_workspace (name, slug, enabled, row_version, created_at, updated_at, tenant_type, tenant_id, host_scope) '
            . "SELECT 'Taken', CASE WHEN i = 1 THEN 'imported_api' ELSE 'imported_api_' || i END, 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', 'org', 'acme', '' FROM n",
        );
    }

    private function workspace(string $name): ApiWorkspace
    {
        return (new ApiWorkspace($name, ''))->assignTenant($this->tenant);
    }
}
