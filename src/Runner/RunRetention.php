<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioEntityManagerResolver;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Privacy\BatchWriter;
use Psr\Log\LoggerInterface;

use function count;
use function is_numeric;
use function sprintf;

use const DATE_ATOM;

/**
 * Retention of the collection runs (1.27.0, spec 004; `runner.retention_days`, 0 = keep forever). Each batch reads the
 * ids of the oldest runs started before the cut-off (index `idx_run_started_at`, no lock), then deletes their result
 * rows and the runs by id in one short write unit ({@see BatchWriter}): live runs keep writing while it runs
 * (REQ-RUNTIME-003 rule 9). A run left `running` by a process that died is removed with the others once it is old
 * enough. Refuses to run inside an open transaction. Logs the cut-off and the counts only. Stateless (worker-safe).
 *
 * @internal
 */
final readonly class RunRetention
{
    /** Attempts of one batch on a lock conflict before the conflict propagates. */
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private ApiStudioEntityManagerResolver $managers,
        private int $retentionDays = 30,
        private int $batchSize = 500,
        private ?LoggerInterface $logger = null,
        private bool $enabled = false,
    ) {
    }

    /**
     * Whether `runner.enabled` is on (the run tables exist).
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function cutoff(?DateTimeImmutable $now = null): ?DateTimeImmutable
    {
        return !$this->enabled || $this->retentionDays <= 0 ? null : ($now ?? new DateTimeImmutable())->sub(new DateInterval(sprintf('P%dD', $this->retentionDays)));
    }

    /**
     * Runs started before the cut-off (0 with retention off).
     */
    public function expiredRuns(?DateTimeImmutable $now = null): int
    {
        $cutoff = $this->cutoff($now);
        if ($cutoff === null) {
            return 0;
        }
        $manager    = $this->managers->entityManager();
        $connection = $manager->getConnection();
        $before     = Type::getType(Types::DATETIME_IMMUTABLE)->convertToDatabaseValue($cutoff, $connection->getDatabasePlatform());
        $count      = $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE started_at < ?', $manager->getClassMetadata(ApiRun::class)->getTableName()), [$before]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Deletes the runs started before the cut-off and their results; at most `$maxBatches` batches (null: until done).
     *
     * @return array{deleted: int, batches: int, complete: bool}
     */
    public function purge(?int $maxBatches = null, ?DateTimeImmutable $now = null): array
    {
        $cutoff = $this->cutoff($now);
        if ($cutoff === null) {
            return ['deleted' => 0, 'batches' => 0, 'complete' => true];
        }

        $manager    = $this->managers->entityManager();
        $connection = $manager->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Api Studio: the run purge commits batch by batch; run it outside a transaction.');
        }

        $runs     = $manager->getClassMetadata(ApiRun::class)->getTableName();
        $results  = $manager->getClassMetadata(ApiRunResult::class)->getTableName();
        $before   = Type::getType(Types::DATETIME_IMMUTABLE)->convertToDatabaseValue($cutoff, $connection->getDatabasePlatform());
        $select   = $connection->getDatabasePlatform()->modifyLimitQuery(sprintf('SELECT id FROM %s WHERE started_at < ? ORDER BY started_at, id', $runs), $this->batchSize);
        $writer   = new BatchWriter($connection, $this->logger, self::MAX_ATTEMPTS);
        $deleted  = 0;
        $batches  = 0;
        $complete = false;

        $this->logger?->info('Api Studio: run purge started.', ['bundle' => 'api_studio', 'cutoff' => $cutoff->format(DATE_ATOM), 'batch_size' => $this->batchSize]);
        while ($maxBatches === null || $batches < $maxBatches) {
            $ids = [];
            foreach ($connection->fetchFirstColumn($select, [$before]) as $id) {
                $ids[] = is_numeric($id) ? (int) $id : 0;
            }
            if ($ids === []) {
                $complete = true;

                break;
            }

            $deleted += $writer->write(static function () use ($connection, $results, $runs, $ids): int {
                // The results first: no reliance on ON DELETE CASCADE (SQLite without foreign keys).
                BatchWriter::eachId($connection, sprintf('DELETE FROM %s WHERE run_id = ?', $results), $ids);

                return BatchWriter::eachId($connection, sprintf('DELETE FROM %s WHERE id = ?', $runs), $ids);
            });
            ++$batches;
            if (count($ids) < $this->batchSize) {
                $complete = true;

                break;
            }
        }
        $this->logger?->info('Api Studio: run purge finished.', ['bundle' => 'api_studio', 'deleted' => $deleted, 'batches' => $batches, 'complete' => $complete]);

        return ['deleted' => $deleted, 'batches' => $batches, 'complete' => $complete];
    }
}
