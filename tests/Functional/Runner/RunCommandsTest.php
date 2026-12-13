<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Nowo\ApiStudioBundle\Command\RunCollectionCommand;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Nowo\ApiStudioBundle\Runner\RunRetention;
use Nowo\ApiStudioBundle\Tests\Support\LimitCheckRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function count;
use function file_get_contents;
use function implode;
use function is_file;
use function is_object;
use function json_decode;
use function memory_get_usage;
use function method_exists;
use function preg_replace;
use function round;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * 1.27.0 (spec 004 FR-TEST-004): `nowo:api-studio:run` (same runner as the page, source `cli`, cli / json / junit
 * reports, exit codes 0 / 1 / 2) and `nowo:api-studio:runs:purge` (retention in batches).
 */
final class RunCommandsTest extends RunnerTestCase
{
    protected static function kernelEnvironment(): string
    {
        return 'runner_folders';
    }

    public function testAPassingFolderRunExitsZeroWithTheCliTable(): void
    {
        $tester = $this->command('nowo:api-studio:run');

        self::assertSame(0, $tester->execute(['workspace' => 'runs', '--service' => 'orders', '--folder' => (string) $this->run['folder'], '--environment' => 'prod']));
        $display = self::flat($tester->getDisplay());
        self::assertStringContainsString('GET Get invoice', $display);
        self::assertStringContainsString('1/1', $display);
        self::assertMatchesRegularExpression('/Run #\d+ passed: 1 request\(s\), 1 passed, 0 failed; assertions 1 passed, 0 failed\./', $display);
        $run = $this->lastRun();
        self::assertSame([ApiRun::SOURCE_CLI, null, 'Prod'], [$run->getSource(), $run->getStartedBy(), $run->getEnvironmentName()]);
    }

    public function testAFailedRunExitsOneAndTheReportsGoToTheOutputOrAFile(): void
    {
        $tester = $this->command('nowo:api-studio:run');
        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => (string) $this->run['service'], '--environment' => (string) $this->run['environment'], '--reporter' => 'json', '--bail' => true]));
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame(['failed', 'cli'], [$report['run']['status'] ?? null, $report['run']['source'] ?? null]);

        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders']));
        self::assertStringContainsString('Run #', self::flat($tester->getDisplay()));
        self::assertStringContainsString('failed: 3 request(s), 2 passed, 1 failed', self::flat($tester->getDisplay()));

        $file = sys_get_temp_dir() . '/' . uniqid('api-studio-run-', true) . '.xml';
        try {
            self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders', '--reporter' => 'junit', '--output' => $file]));
            self::assertStringContainsString('report written to', self::flat($tester->getDisplay()));
            self::assertStringContainsString('<failure message="HTTP 500">', (string) file_get_contents($file));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }

        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders', '--reporter' => 'junit', '--output' => '/nonexistent-api-studio-dir/report.xml']));
        self::assertStringContainsString('could not be written', self::flat($tester->getDisplay()));
        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders', '--reporter' => 'junit']));
        self::assertStringContainsString('<testsuites name="Api Studio run #', self::flat($tester->getDisplay()));
    }

    public function testAHostRefusalStopsTheRunAndExitsOne(): void
    {
        $checks           = new LimitCheckRecorder();
        $checks->denyCall = 1;
        $dispatcher       = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, $checks);

        $tester = $this->command('nowo:api-studio:run');
        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders']));
        self::assertStringContainsString('Stopped: a request was not sent, a limit of the account was reached (runs_exhausted).', self::flat($tester->getDisplay()));
        self::assertSame([RunStatus::Denied, 0, 'collection_run'], [$this->lastRun()->getStatus(), $this->lastRun()->getRequestCount(), $checks->runCheck(0)->source]);
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'unknown reporter' => [['--service' => 'orders', '--reporter' => 'xml'], '--reporter must be cli, json or junit.'];
        yield 'iterations not a number' => [['--service' => 'orders', '--iterations' => '0'], '--iterations must be a positive integer.'];
        yield 'actor with spaces' => [['--service' => 'orders', '--as' => 'u 1'], '--as must be an opaque actor id'];
        yield 'invalid scope' => [['--service' => 'orders', '--scope' => 'not a scope!'], '--scope is not a valid scope value.'];
        yield 'unknown workspace' => [['workspace' => 'nope', '--service' => 'orders'], 'Workspace not found (or not allowed).'];
        yield 'actor without permission checker' => [['--service' => 'orders', '--as' => 'u:1'], 'Workspace not found (or not allowed).'];
        yield 'no service' => [[], 'Service not found in this workspace'];
        yield 'unknown service' => [['--service' => '999999'], 'Service not found in this workspace'];
        yield 'folder not a number' => [['--service' => 'orders', '--folder' => 'billing'], 'Folder not found in this service.'];
        yield 'unknown folder' => [['--service' => 'orders', '--folder' => '999999'], 'Folder not found in this service.'];
        yield 'empty environment' => [['--service' => 'orders', '--environment' => ''], 'Environment not found in this workspace.'];
        yield 'unknown environment' => [['--service' => 'orders', '--environment' => 'staging'], 'Environment not found in this workspace.'];
        yield 'too many iterations' => [['--service' => 'orders', '--iterations' => '4'], 'refused before anything was sent (too_many_iterations)'];
        yield 'nothing to run' => [['--service' => 'empty'], 'refused before anything was sent (nothing_to_run)'];
    }

    /**
     * @param array<string, bool|string> $options
     */
    #[DataProvider('refusals')]
    public function testRefusalsExitTwoAndSendNothing(array $options, string $message): void
    {
        $tester = $this->command('nowo:api-studio:run');

        self::assertSame(RunCollectionCommand::EXIT_REFUSED, $tester->execute($options + ['workspace' => 'runs']));
        self::assertStringContainsString($message, self::flat($tester->getDisplay()));
        self::assertSame(0, $this->entityManager()->getRepository(ApiRun::class)->count([]));
    }

    public function testTheRunnerNeverUsesAnotherWorkspacesEnvironment(): void
    {
        $manager = $this->entityManager();
        $other   = new ApiWorkspace('Other', 'other-runs');
        $foreign = new ApiEnvironment('Foreign', 'foreign');
        $other->addEnvironment($foreign);
        $manager->persist($other);
        $manager->persist($foreign);
        $manager->flush();
        $service = $manager->find(ApiService::class, $this->run['service']);
        self::assertInstanceOf(ApiService::class, $service);
        $runner = self::getContainer()->get(CollectionRunner::class);
        self::assertInstanceOf(CollectionRunner::class, $runner);

        try {
            $runner->run(new RunPlan($service, environment: $foreign));
            self::fail('another workspace\'s environment was accepted');
        } catch (RunRefusedException $refused) {
            self::assertSame(RunRefusedException::ENVIRONMENT, $refused->reason);
        }
        self::assertSame(0, $manager->getRepository(ApiRun::class)->count([]));
    }

    /**
     * Worker mode (REQ-RUNTIME-003, FrankenPHP without kernel reset): one kernel runs many collection runs; the entity
     * manager's identity map and the memory stay flat (each result is flushed and detached, nothing is kept in a
     * service between runs).
     */
    public function testManyRunsInOneKernelKeepMemoryAndTheIdentityMapFlat(): void
    {
        $runner  = self::getContainer()->get(CollectionRunner::class);
        $manager = $this->entityManager();
        self::assertInstanceOf(CollectionRunner::class, $runner);
        $service = $manager->find(ApiService::class, $this->run['service']);
        self::assertInstanceOf(ApiService::class, $service);

        $marks = [];
        for ($batch = 0; $batch < 6; ++$batch) {
            for ($i = 0; $i < 20; ++$i) {
                $run = $runner->run(new RunPlan($service, iterations: 2));
                self::assertSame(6, $run->getRequestCount());
                $manager->detach($run);
            }
            $this->forgetDebugData();
            $marks[] = memory_get_usage();
        }

        self::assertSame(0, $manager->getUnitOfWork()->size() - $this->baseSize($manager), 'no run or result left in the identity map');
        self::assertLessThan(1024 * 1024, (int) end($marks) - (int) $marks[1], 'memory per batch of 20 runs: ' . implode(', ', array_map(static fn (int $m): string => (string) round($m / 1024), $marks)) . ' KiB');
        self::assertSame(120, $manager->getRepository(ApiRun::class)->count([]));
    }

    private function baseSize(EntityManagerInterface $manager): int
    {
        $size = 0;
        foreach ($manager->getUnitOfWork()->getIdentityMap() as $class => $entities) {
            if ($class !== ApiRun::class && $class !== ApiRunResult::class) {
                $size += count($entities);
            }
        }

        return $size;
    }

    /**
     * What the debug test kernel keeps per call only because of kernel.debug (a production worker has none of it).
     */
    private function forgetDebugData(): void
    {
        $container = self::getContainer();
        foreach (['doctrine.debug_data_holder' => 'reset', 'logger' => 'clear', 'debug.event_dispatcher' => 'reset'] as $id => $method) {
            $service = $container->has($id) ? $container->get($id) : null;
            if (is_object($service) && method_exists($service, $method)) {
                $service->{$method}();
            }
        }
    }

    public function testThePurgeDeletesOldRunsInBatches(): void
    {
        $this->command('nowo:api-studio:run')->execute(['workspace' => 'runs', '--service' => 'orders', '--folder' => (string) $this->run['folder']]);
        $manager   = $this->entityManager();
        $workspace = $manager->find(ApiWorkspace::class, $this->run['workspace']);
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        for ($i = 0; $i < 11; ++$i) {
            $manager->persist(new ApiRun($workspace, 'Orders', ApiRun::SOURCE_UI, 1));
        }
        $manager->flush();
        $connection = $manager->getConnection();
        // The CLI run and 10 seeded ones are old; the newest stays.
        $connection->executeStatement("UPDATE api_studio_run SET started_at = '2001-01-01 00:00:00' WHERE id < (SELECT MAX(id) FROM api_studio_run)");

        $purge = $this->command('nowo:api-studio:runs:purge');
        self::assertSame(0, $purge->execute(['--dry-run' => true]));
        self::assertStringContainsString('11 run(s) started before', self::flat($purge->getDisplay()));
        self::assertSame(2, $purge->execute(['--max-batches' => '0']));
        self::assertStringContainsString('--max-batches must be a positive integer.', self::flat($purge->getDisplay()));

        // Batches of 10 (purge_batch_size of this kernel): one batch leaves the 11th old run for the next call.
        self::assertSame(0, $purge->execute(['--max-batches' => '1']));
        self::assertStringContainsString('Deleted 10 run(s)', self::flat($purge->getDisplay()));
        self::assertStringContainsString('Older runs remain', self::flat($purge->getDisplay()));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_run_result'), 'the results went with their run');
        self::assertSame(0, $purge->execute([]));
        self::assertStringContainsString('Deleted 1 run(s)', self::flat($purge->getDisplay()));
        self::assertStringNotContainsString('Older runs remain', self::flat($purge->getDisplay()));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_run'));

        $connection->executeStatement("UPDATE api_studio_run SET started_at = '2001-01-01 00:00:00'");
        $retention = self::getContainer()->get(RunRetention::class);
        self::assertInstanceOf(RunRetention::class, $retention);
        self::assertTrue($retention->isEnabled());
        self::assertSame(1, $retention->expiredRuns());
        self::assertSame(['deleted' => 0, 'batches' => 0, 'complete' => false], $retention->purge(0), 'no batch allowed: not complete');
        self::assertSame(['deleted' => 1, 'batches' => 1, 'complete' => true], $retention->purge(5));
        self::assertSame(['deleted' => 0, 'batches' => 0, 'complete' => true], $retention->purge(), 'nothing left to delete');

        $connection->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            $retention->purge();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * The display on one line (SymfonyStyle wraps long messages).
     */
    private static function flat(string $display): string
    {
        return (string) preg_replace('/\s+/', ' ', $display);
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application($this->client->getKernel()))->find($name));
    }
}
