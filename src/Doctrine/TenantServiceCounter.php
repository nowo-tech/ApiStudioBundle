<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;

use function array_filter;
use function array_map;
use function array_values;
use function count;

/**
 * The lazy `serviceCount()` of {@see ApiServiceCreateCheckEvent} and {@see ApiWorkspaceMoveCheckEvent} (1.26.0, Beacon
 * Q4): the services a tenant stores now, every scope included (without tenancy: every service), counted with the
 * tenant SQL filter suspended so the request's own tenant or scope never narrows it.
 *
 * Inside a transaction (every create and move source runs in its write unit) the count is serialised per tenant
 * (REQ-RUNTIME-003), like VaultBundle's `itemCount()`:
 *
 * - PostgreSQL: a transaction-scoped advisory lock on a stable hash of the tenant key
 *   (`pg_advisory_xact_lock(hashtextextended(…, 0))`, released at commit or rollback), then a plain read, which sees
 *   what the previous holder committed (READ COMMITTED). It also covers a tenant without workspaces and locks no row;
 * - other platforms: the tenant's workspace rows are locked first (`SELECT … FOR UPDATE`, in id order), then the
 *   services of exactly those workspaces are read (`s.workspace IN (:locked ids)`) with a locking read (`FOR SHARE` /
 *   `LOCK IN SHARE MODE`), which sees every row committed before the locks were granted. While the workspace rows are
 *   locked no other transaction can add a service to them (the foreign key check of an insert waits for the parent
 *   row). On MySQL / MariaDB the bundle's own write units run at READ COMMITTED ({@see CountingUnitIsolation}, audit
 *   ZHO-L1), so these reads lock the counted tenant's rows only, no index gap: another tenant's insert never waits for
 *   them. Inside a transaction the host opened at REPEATABLE READ (the default) InnoDB also locks the gaps around those
 *   rows, and another tenant's insert into a workspace whose id falls between the tenant's ones waits until the commit.
 *   Two writers in two workspaces of one tenant may deadlock there: one of them fails with a lock conflict (409
 *   `CONFLICT_001` on a page; the seeder retries) and nothing of it is written. Without tenancy every workspace row is
 *   locked, so the counting writes of the instance run one after the other.
 *
 * Tenant keys compare exactly (REQ-SEC-006): the rows read are filtered with `===` too. Stateless (worker-safe).
 *
 * @internal the counter behind the check events, not a public API of the bundle (1.26.0)
 */
final class TenantServiceCounter
{
    /** Namespace of the PostgreSQL advisory lock key (the tenant key follows). */
    public const LOCK_PREFIX = 'nowo_api_studio.services:';

    public static function count(EntityManagerInterface $manager, ApiStudioTenant $tenant): int
    {
        $filters   = $manager->getFilters();
        $suspended = $filters->isEnabled(TenantSqlFilter::NAME);
        if ($suspended) {
            $filters->suspend(TenantSqlFilter::NAME);
        }

        try {
            return self::countUnfiltered($manager, $tenant);
        } finally {
            if ($suspended) {
                $filters->restore(TenantSqlFilter::NAME);
            }
        }
    }

    private static function countUnfiltered(EntityManagerInterface $manager, ApiStudioTenant $tenant): int
    {
        $tenancy    = $manager->getClassMetadata(ApiWorkspace::class)->hasField('tenantType');
        $where      = $tenancy ? ' WHERE w.tenantType = :type AND w.tenantId = :id' : '';
        $connection = $manager->getConnection();
        if ($connection->isTransactionActive() && !self::tenantLock($connection, $tenant)) {
            return self::countLocked($manager, $tenant, $tenancy, $where);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = self::bind($manager->createQuery('SELECT s.id AS id' . ($tenancy ? ', w.tenantType AS type, w.tenantId AS tenant' : '') . ' FROM ' . ApiService::class . ' s JOIN s.workspace w' . $where), $tenancy, $tenant)
            ->getScalarResult();
        if (!$tenancy) {
            return count($rows);
        }

        return count(array_filter($rows, static fn (array $row): bool => self::owns($row, $tenant)));
    }

    /**
     * Row locks (MySQL / MariaDB, other non-PostgreSQL platforms): the tenant's workspace rows `FOR UPDATE`, then a
     * locking read of the services of exactly those workspaces (audit ZHO-L1: no scan, so no lock, outside them).
     */
    private static function countLocked(EntityManagerInterface $manager, ApiStudioTenant $tenant, bool $tenancy, string $where): int
    {
        /** @var list<array<string, mixed>> $workspaces */
        $workspaces = self::bind($manager->createQuery('SELECT w.id AS id' . ($tenancy ? ', w.tenantType AS type, w.tenantId AS tenant' : '') . ' FROM ' . ApiWorkspace::class . ' w' . $where . ' ORDER BY w.id ASC'), $tenancy, $tenant)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getScalarResult();
        $services = 'SELECT s.id FROM ' . ApiService::class . ' s';
        if ($tenancy) {
            // Exact keys (REQ-SEC-006): a look-alike tenant's workspace is locked by the collation, never counted.
            $ids = array_map(static fn (array $row): int => (int) $row['id'], array_values(array_filter($workspaces, static fn (array $row): bool => self::owns($row, $tenant))));
            if ($ids === []) {
                return 0;
            }

            return count($manager->createQuery($services . ' WHERE s.workspace IN (:workspaces)')
                ->setParameter('workspaces', $ids, ArrayParameterType::INTEGER)
                ->setLockMode(LockMode::PESSIMISTIC_READ)
                ->getScalarResult());
        }

        return count($manager->createQuery($services)->setLockMode(LockMode::PESSIMISTIC_READ)->getScalarResult());
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function owns(array $row, ApiStudioTenant $tenant): bool
    {
        return ($row['type'] ?? null) === $tenant->type && ($row['tenant'] ?? null) === $tenant->id;
    }

    private static function bind(Query $query, bool $tenancy, ApiStudioTenant $tenant): Query
    {
        return $tenancy ? $query->setParameter('type', $tenant->type)->setParameter('id', $tenant->id) : $query;
    }

    /**
     * PostgreSQL: waits for the transaction-scoped advisory lock of the tenant (released at commit or rollback) and
     * returns true; false on other platforms (they lock rows instead).
     */
    private static function tenantLock(Connection $connection, ApiStudioTenant $tenant): bool
    {
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return false;
        }

        $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK_PREFIX . $tenant->key()])->free();

        return true;
    }
}
