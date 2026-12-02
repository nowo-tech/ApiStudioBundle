<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * One write as one transaction (1.26.0, REQ-RUNTIME-003 rules 1 and 4) for the writers that had none: the demo seed
 * command and `nowo:api-studio:tenant:move`, so their limit checks run inside the unit and the lazy, locked
 * `serviceCount()` of the check events holds its lock until the write commits. Runs `$write`, flushes and commits.
 *
 * On any failure only the levels this unit opened are rolled back, savepoint-aware; when MySQL / MariaDB already
 * rolled the whole transaction back after a deadlock (the savepoint is gone) the connection is closed so its nesting
 * level is 0 again (audit ZH-M1). The original failure is rethrown; the entity manager stays open. Stateless.
 *
 * @internal not a public API of the bundle (1.26.0)
 */
final class ApiStudioWriteUnit
{
    /**
     * @template T
     *
     * @param callable(): T $write
     * @param bool $readCommitted true when the write may count (limit checks asked): see {@see CountingUnitIsolation}
     *
     * @return T
     */
    public static function run(EntityManagerInterface $manager, callable $write, bool $readCommitted = false): mixed
    {
        $connection = $manager->getConnection();
        $level      = $connection->getTransactionNestingLevel();
        // Audit ZHO-L1 / ZHQ-I2: READ COMMITTED on MySQL / MariaDB when this unit opens the transaction (no gap locks),
        // only when the caller can count (a check dispatcher is wired); otherwise the host's default isolation stays.
        if ($readCommitted) {
            CountingUnitIsolation::beforeBegin($connection);
        }
        $connection->beginTransaction();
        try {
            $result = $write();
            $manager->flush();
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

            throw $e;
        }
    }
}
