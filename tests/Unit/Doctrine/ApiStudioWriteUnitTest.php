<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioWriteUnit;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

use function array_shift;

/**
 * 1.26.0: the write unit of the demo seed and the tenant move commits once, rolls back only its own levels and closes
 * the connection when a deadlock already destroyed its savepoint; the original failure is rethrown.
 */
final class ApiStudioWriteUnitTest extends TestCase
{
    public function testFlushesAndCommitsAndReturnsTheResult(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $manager->expects(self::once())->method('flush');

        $result = new stdClass();
        self::assertSame($result, ApiStudioWriteUnit::run($manager, static fn (): stdClass => $result));
    }

    public function testReadCommittedIsAskedOnlyWhenTheCallerCanCount(): void
    {
        foreach ([true => 1, false => 0] as $readCommitted => $times) {
            $connection = $this->createMock(Connection::class);
            $connection->method('getTransactionNestingLevel')->willReturn(0);
            $connection->method('isTransactionActive')->willReturn(false);
            $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
            $connection->method('fetchOne')->willReturn('ROW');
            $connection->expects(self::exactly($times))->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $manager = $this->createStub(EntityManagerInterface::class);
            $manager->method('getConnection')->willReturn($connection);

            ApiStudioWriteUnit::run($manager, static fn (): int => 1, (bool) $readCommitted);
        }
    }

    public function testAFailureRollsBackOnlyItsOwnLevelsAndRethrows(): void
    {
        // A caller's transaction is open (level 1); the unit opens level 2 and rolls back to 1.
        $levels     = [1, 2, 1];
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static function () use (&$levels): int {
            return (int) array_shift($levels);
        });
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('close');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $failure = new RuntimeException('refused');

        try {
            ApiStudioWriteUnit::run($manager, self::failing($failure));
            self::fail('Expected the original failure.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testARollbackThatFailsClosesTheConnection(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnOnConsecutiveCalls(0, 1);
        $connection->method('rollBack')->willThrowException(new RuntimeException('SAVEPOINT does not exist'));
        $connection->expects(self::once())->method('close');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $failure = new RuntimeException('deadlock');

        try {
            ApiStudioWriteUnit::run($manager, self::failing($failure));
            self::fail('Expected the original failure.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    /**
     * @return callable(): int
     */
    private static function failing(RuntimeException $failure): callable
    {
        return static function () use ($failure): int {
            if ($failure->getMessage() !== '') {
                throw $failure;
            }

            return 0;
        };
    }
}
