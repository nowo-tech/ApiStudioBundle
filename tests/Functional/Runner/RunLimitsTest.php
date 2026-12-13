<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use DateTimeImmutable;
use Nowo\ApiStudioBundle\Command\RunCollectionCommand;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiRunCompletedEvent;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_values;
use function preg_replace;
use function sprintf;
use function usleep;

/**
 * 1.27.1 (audit ZIC-3): `runner.max_concurrent_runs` (running runs per actor and workspace, counted under the
 * workspace row lock; dead rows past the window are not counted) and `runner.max_run_seconds` (checked before each
 * request; the run finishes `failed` with the code `time_limit`). The "runner_limits" kernel: 1 run, 1 second.
 */
final class RunLimitsTest extends RunnerTestCase
{
    /** @var list<object> */
    private array $events = [];

    protected static function kernelEnvironment(): string
    {
        return 'runner_limits';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher()->addListener(ApiRunCompletedEvent::class, function (object $event): void {
            $this->events[] = $event;
        });
    }

    public function testRunningRunsOfTheSameActorAreLimited(): void
    {
        // Another actor's running run does not count.
        $this->runningRun('u:other');
        $this->submitRun();
        self::assertResponseRedirects();

        // That actor's own start is refused (actor ids compare exactly: 'u:Other' still may start).
        $service = $this->entityManager()->find(ApiService::class, $this->run['service']);
        self::assertInstanceOf(ApiService::class, $service);
        $runner = self::getContainer()->get(CollectionRunner::class);
        self::assertInstanceOf(CollectionRunner::class, $runner);
        try {
            $runner->run(new RunPlan($service, actorId: 'u:other'));
            self::fail('the actor already has a running run');
        } catch (RunRefusedException $refused) {
            self::assertSame(RunRefusedException::TOO_MANY_RUNNING, $refused->reason);
        }
        self::assertSame(RunStatus::Failed, $runner->run(new RunPlan($service, actorId: 'u:Other'))->getStatus());
        $this->entityManager()->clear();

        // The anonymous actor (this client) has one running: the next start is refused, nothing written or sent.
        $stuck = $this->runningRun(null);
        $runs  = $this->entityManager()->getRepository(ApiRun::class)->count([]);
        $this->submitRun();
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('You already have too many runs in progress in this workspace.', (string) $this->client->getResponse()->getContent());
        self::assertSame($runs, $this->entityManager()->getRepository(ApiRun::class)->count([]));

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nowo:api-studio:run'));
        self::assertSame(RunCollectionCommand::EXIT_REFUSED, $tester->execute(['workspace' => 'runs', '--service' => 'orders']));
        self::assertStringContainsString('(too_many_running)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));

        // A running row older than max_run_seconds + 5 minutes is a dead process: not counted.
        $this->entityManager()->createQuery('UPDATE ' . ApiRun::class . ' r SET r.startedAt = :old WHERE r.id = :id')
            ->setParameter('old', new DateTimeImmutable('-1 hour'))
            ->setParameter('id', $stuck)
            ->execute();
        $this->submitRun();
        self::assertResponseRedirects();
        self::assertSame(RunStatus::Failed, $this->lastRun()->getStatus());
    }

    public function testARunPastItsTimeLimitStopsBeforeTheNextRequest(): void
    {
        $calls = 0;
        $this->dispatcher()->addListener(ApiRequestRunCheckEvent::class, static function () use (&$calls): void {
            if (++$calls === 1) {
                usleep(1_100_000);
            }
        });

        $this->submitRun();
        $crawler = $this->client->followRedirect();

        $run = $this->lastRun();
        self::assertSame([RunStatus::Failed, CollectionRunner::CODE_TIME_LIMIT, 1, 1], [$run->getStatus(), $run->getDeniedCode(), $run->getRequestCount(), $calls]);
        self::assertCount(1, $this->results($run), 'nothing after the deadline is sent or written');
        self::assertStringContainsString('The run reached its time limit and stopped there.', $crawler->filter('[data-testid="api-studio-run-stopped"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-run-denied"]'));
        $completed = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ApiRunCompletedEvent));
        self::assertCount(1, $completed);
        self::assertSame('failed', $completed[0]->status);

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nowo:api-studio:run'));
        $calls  = 0;
        self::assertSame(RunCollectionCommand::EXIT_FAILED, $tester->execute(['workspace' => 'runs', '--service' => 'orders']));
        self::assertStringContainsString('Stopped (time_limit).', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    private function submitRun(): void
    {
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());
    }

    private function runningRun(?string $actor): int
    {
        $manager   = $this->entityManager();
        $workspace = $manager->find(ApiWorkspace::class, $this->run['workspace']);
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        $run = (new ApiRun($workspace, 'Orders', ApiRun::SOURCE_UI, 1))->setStartedBy($actor);
        $manager->persist($run);
        $manager->flush();
        $manager->clear();

        return (int) $run->getId();
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
