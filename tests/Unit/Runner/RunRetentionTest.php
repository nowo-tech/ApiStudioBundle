<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Runner;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ApiStudioBundle\Command\RunPurgeCommand;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioEntityManagerResolver;
use Nowo\ApiStudioBundle\Runner\RunRetention;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * 1.27.0: the run retention without the runner or with `retention_days: 0` touches no table (the purge rows are covered
 * by the functional RunCommandsTest).
 */
final class RunRetentionTest extends TestCase
{
    public function testRunnerOffOrRetentionZeroPurgesNothing(): void
    {
        $now = new DateTimeImmutable('2026-12-03 10:00:00');
        foreach ([[false, 30, 'not enabled'], [true, 0, 'retention is disabled']] as [$enabled, $days, $note]) {
            $retention = new RunRetention(new ApiStudioEntityManagerResolver($this->createStub(ManagerRegistry::class)), $days, 10, null, $enabled);

            self::assertSame($enabled, $retention->isEnabled());
            self::assertNull($retention->cutoff($now));
            self::assertSame(0, $retention->expiredRuns($now));
            self::assertSame(['deleted' => 0, 'batches' => 0, 'complete' => true], $retention->purge(null, $now));

            $tester = new CommandTester(new RunPurgeCommand($retention));
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString($note, $tester->getDisplay());
        }

        $kept = new RunRetention(new ApiStudioEntityManagerResolver($this->createStub(ManagerRegistry::class)), 30, 10, null, true);
        self::assertSame('2026-11-03', $kept->cutoff($now)?->format('Y-m-d'));
    }
}
