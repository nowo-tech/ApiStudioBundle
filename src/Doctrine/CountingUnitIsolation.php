<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

/**
 * Audit ZHO-L1 (1.26.0): on MySQL / MariaDB the write units that may count a tenant's services
 * ({@see TenantServiceCounter}: New service, the imports, the seeder, the demo seed, the tenant and scope moves) start
 * their own transaction at READ COMMITTED. InnoDB then takes no gap locks for the counter's locking reads, so they lock
 * the counted tenant's rows only and never make another tenant's insert wait; the count still sees every row committed
 * before the counter's locks were granted. REPEATABLE READ cannot give both: a plain read there may come from an older
 * snapshot, and a locking read locks the gaps of the scanned indexes, which hold other tenants' keys too.
 *
 * Only asked when a check dispatcher is wired (`ApiStudioLimitGuard::asksChecks()`, audit ZHQ-I2).
 *
 * Called right before the unit's `beginTransaction()`: `SET TRANSACTION ISOLATION LEVEL …` without SESSION or GLOBAL
 * applies to the next transaction only, so the session's level is untouched. Changes nothing when a transaction is
 * already open (the host's or an outer unit's: its isolation level stays the host's), on other platforms (PostgreSQL
 * counts under an advisory lock), or when the session logs statements (`binlog_format` STATEMENT refuses InnoDB writes
 * under READ COMMITTED). Stateless (worker-safe).
 *
 * @internal not a public API of the bundle (1.26.0)
 */
final class CountingUnitIsolation
{
    public static function beforeBegin(Connection $connection): void
    {
        if ($connection->isTransactionActive() || !$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        try {
            if ($connection->fetchOne('SELECT @@SESSION.binlog_format') === 'STATEMENT') {
                return;
            }
        } catch (DbalException) {
            // A server without the variable has no statement-based binary log either.
        }

        $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
}
