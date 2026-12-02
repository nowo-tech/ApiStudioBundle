<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\ApiStudioBundle\Doctrine\CountingUnitIsolation;
use PHPUnit\Framework\TestCase;

/**
 * Audit ZHO-L1 (1.26.0): the counting write units start their own transaction at READ COMMITTED on MySQL / MariaDB
 * only, never inside an open transaction, never with a statement-based binary log.
 */
final class CountingUnitIsolationTest extends TestCase
{
    public function testMySqlAndMariaDbStartTheNextTransactionAtReadCommitted(): void
    {
        foreach ([new MySQLPlatform(), new MariaDBPlatform()] as $platform) {
            $connection = $this->createMock(Connection::class);
            $connection->method('isTransactionActive')->willReturn(false);
            $connection->method('getDatabasePlatform')->willReturn($platform);
            $connection->expects(self::once())->method('fetchOne')->with('SELECT @@SESSION.binlog_format')->willReturn('ROW');
            $connection->expects(self::once())->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

            CountingUnitIsolation::beforeBegin($connection);
        }
    }

    public function testAnOpenTransactionKeepsItsIsolationLevel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('executeStatement');

        CountingUnitIsolation::beforeBegin($connection);
    }

    public function testOtherPlatformsAreLeftAlone(): void
    {
        foreach ([new PostgreSQLPlatform(), new SQLitePlatform()] as $platform) {
            $connection = $this->createMock(Connection::class);
            $connection->method('isTransactionActive')->willReturn(false);
            $connection->method('getDatabasePlatform')->willReturn($platform);
            $connection->expects(self::never())->method('fetchOne');
            $connection->expects(self::never())->method('executeStatement');

            CountingUnitIsolation::beforeBegin($connection);
        }
    }

    public function testAStatementBasedBinaryLogKeepsTheSessionLevel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('fetchOne')->willReturn('STATEMENT');
        $connection->expects(self::never())->method('executeStatement');

        CountingUnitIsolation::beforeBegin($connection);
    }

    public function testAServerWithoutTheBinlogFormatVariableStillGetsReadCommitted(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('fetchOne')->willThrowException($this->createStub(DriverException::class));
        $connection->expects(self::once())->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

        CountingUnitIsolation::beforeBegin($connection);
    }
}
