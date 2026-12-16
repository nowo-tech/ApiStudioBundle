<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Service\ImportExport\SlugHelper;
use Throwable;

use function array_diff;
use function array_map;
use function array_values;
use function is_string;
use function rtrim;
use function spl_object_id;
use function str_starts_with;
use function substr;

/**
 * An import into a workspace the same request creates (1.29, import without a workspace) as one write unit
 * (REQ-RUNTIME-003): one transaction that inserts the workspace (a free slug of the request's tenant and scope), runs
 * `$created` (the created event, the import check), then the import through {@see WorkspaceImportUnit} (nested: the
 * workspace row and its environments locked, the import, the flush) and commits. Creation and import are atomic: on
 * any failure every level this unit opened is rolled back (savepoint-aware; the connection is closed when a deadlock
 * already destroyed the savepoint, audit ZH-M1), so no workspace, service or endpoint remains.
 *
 * The entity manager is never cleared (it may be the host's): after a failure only the Api Studio entities this unit
 * added to the unit of work are detached, so no later flush of the request — or of the next request on a kept-alive
 * worker — writes a half import. The original failure is rethrown. Stateless (worker-safe).
 *
 * @internal the write unit of the import-without-workspace page, not a public API of the bundle (1.29)
 */
final class NewWorkspaceImportUnit
{
    /**
     * Most slugs tried for one new workspace: the name's slug and its `_2` … `_<n>` suffixes; all of them taken:
     * {@see WorkspaceSlugExhaustedException} (422, not a retryable conflict).
     */
    public const MAX_SLUG_CANDIDATES = 10_000;

    /** Candidate slugs looked up per query (an exact `IN` list, never a LIKE scan). */
    public const SLUG_BATCH = 200;

    /** Longest base of a generated slug: room for a `_<n>` suffix within the 128-character column. */
    private const SLUG_BASE_MAX = 118;

    /**
     * @template T
     *
     * @param callable(): void $created Runs after the workspace row is inserted, inside the transaction
     * @param callable(): T $import Runs under the locks of {@see WorkspaceImportUnit::run()}
     * @param bool $readCommitted true when the import may count (limit checks asked)
     *
     * @return T
     */
    public static function run(EntityManagerInterface $manager, ApiWorkspace $workspace, callable $created, callable $import, bool $readCommitted = false): mixed
    {
        $connection = $manager->getConnection();
        $level      = $connection->getTransactionNestingLevel();
        $known      = self::bundleEntities($manager);
        if ($readCommitted) {
            CountingUnitIsolation::beforeBegin($connection);
        }
        $connection->beginTransaction();
        try {
            $workspace->setSlug(self::freeSlug($manager, $workspace));
            $manager->persist($workspace);
            try {
                $manager->flush();
            } catch (UniqueConstraintViolationException $taken) {
                // Audit ZKZ-L-2: only the workspace's slug index means another writer took the slug (retryable); any
                // other unique violation is rethrown as it is (an import error).
                if (SlugIndexViolation::matches($manager, $taken, ApiWorkspace::class)) {
                    throw new WorkspaceSlugRaceException($taken);
                }

                throw $taken;
            }
            $created();
            $result = WorkspaceImportUnit::run($manager, $workspace, null, $import);
            $connection->commit();

            return $result;
        } catch (Throwable $e) {
            try {
                while ($connection->getTransactionNestingLevel() > $level) {
                    $connection->rollBack();
                }
            } catch (Throwable) {
                $connection->close();
            }
            self::forget($manager, $known, $workspace);

            throw $e;
        }
    }

    /**
     * A slug for `$workspace` from its name, free among the workspaces of its tenant and scope: the name's slug, else
     * the first free `_2`, `_3`… (audit ZKZ-L-1: exact candidates looked up in batches of {@see self::SLUG_BATCH}, at
     * most {@see self::MAX_SLUG_CANDIDATES}; all taken: {@see WorkspaceSlugExhaustedException}). Read inside the
     * transaction; a writer that takes the same slug meanwhile makes the flush fail on the unique index, and the page
     * answers a conflict.
     *
     * @throws WorkspaceSlugExhaustedException when every candidate is taken
     */
    public static function freeSlug(EntityManagerInterface $manager, ApiWorkspace $workspace): string
    {
        $base     = rtrim(substr(SlugHelper::fromString($workspace->getName(), 'imported_api'), 0, self::SLUG_BASE_MAX), '_');
        $metadata = $manager->getClassMetadata(ApiWorkspace::class);
        for ($first = 1; $first <= self::MAX_SLUG_CANDIDATES; $first += self::SLUG_BATCH) {
            $candidates = [];
            for ($n = $first; $n < $first + self::SLUG_BATCH && $n <= self::MAX_SLUG_CANDIDATES; ++$n) {
                $candidates[] = $n === 1 ? $base : $base . '_' . $n;
            }
            $query = $manager->createQueryBuilder()
                ->select('w.slug')
                ->from(ApiWorkspace::class, 'w')
                ->where('w.slug IN (:candidates)')
                ->setParameter('candidates', $candidates);
            if ($metadata->hasField('tenantType')) {
                $tenant = $workspace->getTenant();
                $query->andWhere('w.tenantType = :tenant_type AND w.tenantId = :tenant_id')
                    ->setParameter('tenant_type', $tenant->type)
                    ->setParameter('tenant_id', $tenant->id);
            }
            if ($metadata->hasField('hostScope')) {
                $query->andWhere('w.hostScope = :host_scope')->setParameter('host_scope', $workspace->getScopeKey());
            }

            /** @var list<array{slug: mixed}> $rows */
            $rows = $query->getQuery()->getScalarResult();
            $free = array_values(array_diff($candidates, array_map(static fn (array $row): string => is_string($row['slug']) ? $row['slug'] : '', $rows)));
            if ($free !== []) {
                return $free[0];
            }
        }

        throw new WorkspaceSlugExhaustedException();
    }

    /**
     * Object ids of the Api Studio entities the unit of work holds (managed or scheduled for insertion).
     *
     * @return array<int, true>
     */
    private static function bundleEntities(EntityManagerInterface $manager): array
    {
        $known = [];
        foreach (self::unitEntities($manager) as $entity) {
            $known[spl_object_id($entity)] = true;
        }

        return $known;
    }

    /**
     * Detaches the Api Studio entities the failed unit added (and the new workspace): the rows were rolled back.
     *
     * @param array<int, true> $known
     */
    private static function forget(EntityManagerInterface $manager, array $known, ApiWorkspace $workspace): void
    {
        try {
            foreach (self::unitEntities($manager) as $entity) {
                if (!isset($known[spl_object_id($entity)]) && $manager->contains($entity)) {
                    $manager->detach($entity);
                }
            }
            if ($manager->contains($workspace)) {
                $manager->detach($workspace);
            }
        } catch (Throwable) {
            // A closed manager (a failed flush) writes nothing more anyway; the original failure is what matters.
        }
    }

    /**
     * @return list<object>
     */
    private static function unitEntities(EntityManagerInterface $manager): array
    {
        $unit     = $manager->getUnitOfWork();
        $entities = [];
        foreach ($unit->getIdentityMap() as $class => $rows) {
            // The host's own entities (same manager) are the host's: left as they are.
            foreach (str_starts_with($class, 'Nowo\ApiStudioBundle\Entity\\') ? $rows : [] as $entity) {
                $entities[] = $entity;
            }
        }
        foreach ($unit->getScheduledEntityInsertions() as $entity) {
            if (str_starts_with($entity::class, 'Nowo\ApiStudioBundle\Entity\\')) {
                $entities[] = $entity;
            }
        }

        return $entities;
    }
}
