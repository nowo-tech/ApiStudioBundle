<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceImportUnit;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Audit ZHQ-I2 (1.26.0): the import unit starts its transaction at READ COMMITTED only when the caller asks for it
 * (a limit check can count); otherwise the host's default isolation level stays and no extra statement is sent.
 */
final class WorkspaceImportUnitIsolationTest extends TestCase
{
    public function testReadCommittedIsAskedOnlyOnRequest(): void
    {
        foreach ([true => 1, false => 0] as $readCommitted => $times) {
            $connection = $this->createMock(Connection::class);
            $connection->method('getTransactionNestingLevel')->willReturn(0);
            $connection->method('isTransactionActive')->willReturn(false);
            $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
            $connection->method('fetchOne')->willReturn('ROW');
            $connection->expects(self::exactly($times))->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $query = $this->createMock(Query::class);
            $query->method('setParameter')->willReturnSelf();
            $query->method('setLockMode')->willReturnSelf();
            $query->method('getScalarResult')->willReturn([]);
            $manager = $this->createStub(EntityManagerInterface::class);
            $manager->method('getConnection')->willReturn($connection);
            $manager->method('createQuery')->willReturn($query);

            $ran = false;
            WorkspaceImportUnit::run($manager, (new ReflectionClass(ApiWorkspace::class))->newInstanceWithoutConstructor(), null, static function () use (&$ran): void {
                $ran = true;
            }, (bool) $readCommitted);
            self::assertTrue($ran);
        }
    }
}
