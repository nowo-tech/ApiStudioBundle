<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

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
 *   services are read with a locking read (`FOR SHARE` / `LOCK IN SHARE MODE`), which sees rows committed after the
 *   transaction's first plain read. Two writers in two workspaces of one tenant may deadlock there on MySQL / MariaDB:
 *   one of them fails with a lock conflict (409 `CONFLICT_001` on a page) and nothing of it is written.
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
        $locking    = $connection->isTransactionActive() && !self::tenantLock($connection, $tenant);
        if ($locking) {
            self::bind($manager->createQuery('SELECT w.id FROM ' . ApiWorkspace::class . ' w' . $where . ' ORDER BY w.id ASC'), $tenancy, $tenant)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getScalarResult();
        }

        $query = self::bind($manager->createQuery('SELECT s.id AS id' . ($tenancy ? ', w.tenantType AS type, w.tenantId AS tenant' : '') . ' FROM ' . ApiService::class . ' s JOIN s.workspace w' . $where), $tenancy, $tenant);
        if ($locking) {
            $query->setLockMode(LockMode::PESSIMISTIC_READ);
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $query->getScalarResult();
        if (!$tenancy) {
            return count($rows);
        }

        $count = 0;
        foreach ($rows as $row) {
            if (($row['type'] ?? null) === $tenant->type && ($row['tenant'] ?? null) === $tenant->id) {
                ++$count;
            }
        }

        return $count;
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
