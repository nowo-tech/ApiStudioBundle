<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Nowo\ApiStudioBundle\Doctrine\CountingUnitIsolation;

use function debug_backtrace;

use const DEBUG_BACKTRACE_IGNORE_ARGS;

/**
 * An SQLite connection that counts the `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` statements of
 * {@see CountingUnitIsolation}: it looks like MySQL to that class only (every other
 * caller, the ORM included, still sees SQLite), and the SET is counted and swallowed.
 */
final class MysqlSpyConnection extends Connection
{
    public int $readCommittedSets = 0;

    /**
     * @param mixed ...$args
     */
    public function getDatabasePlatform(...$args): AbstractPlatform
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? '';
        if ($caller === 'Nowo\\ApiStudioBundle\\Doctrine\\CountingUnitIsolation') {
            return new MySQLPlatform();
        }

        return parent::getDatabasePlatform(...$args);
    }

    /**
     * @param mixed $query
     * @param array<mixed> $params
     * @param mixed $types
     */
    public function fetchOne($query, array $params = [], $types = []): mixed
    {
        if ($query === 'SELECT @@SESSION.binlog_format') {
            return 'ROW';
        }

        return parent::fetchOne($query, $params, $types);
    }

    /**
     * @param mixed $sql
     * @param array<mixed> $params
     * @param array<mixed> $types
     */
    public function executeStatement($sql, array $params = [], array $types = []): int|string
    {
        if ($sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
            ++$this->readCommittedSets;

            return 0;
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
