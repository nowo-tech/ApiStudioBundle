<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Nowo\ApiStudioBundle\Entity\ApiRequestHistory;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Event\ApiRequestExecutedEvent;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiRunCompletedEvent;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Tests\Support\LimitCheckRecorder;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;
use function json_decode;
use function sprintf;

/**
 * 1.27.0 (spec 004 US2): the run form of a service, the run (sent through the console's path, each request asked to
 * the host's run check with source `collection_run`), its report page, the JSON / JUnit downloads and the list.
 */
final class RunPagesTest extends RunnerTestCase
{
    private LimitCheckRecorder $checks;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $this->checks = new LimitCheckRecorder();
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, $this->checks);
        foreach ([ApiRunCompletedEvent::class, ApiRequestExecutedEvent::class] as $event) {
            $dispatcher->addListener($event, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testARunSendsEveryEnabledEndpointInOrderAndReportsIt(): void
    {
        $history = $this->entityManager()->getRepository(ApiRequestHistory::class)->count([]);
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d', $this->run['service'])));
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-run-collection"]'));
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-runs-link"]'));

        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="run_form"]')->form([
            'run_form[environment]' => (string) $this->run['environment'],
            'run_form[iterations]'  => '2',
        ]));
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        $run = $this->lastRun();
        self::assertSame([RunStatus::Failed, 6, 4, 2, 6, 0, 'Prod', 'ui', 'Orders'], [$run->getStatus(), $run->getRequestCount(), $run->getPassedCount(), $run->getFailedCount(), $run->getAssertionsPassed(), $run->getAssertionsFailed(), $run->getEnvironmentName(), $run->getSource(), $run->getTargetName()]);
        self::assertNotNull($run->getFinishedAt());
        $results = $this->results($run);
        self::assertSame(['Get order', 'Get invoice', 'Broken', 'Get order', 'Get invoice', 'Broken'], array_map(static fn (ApiRunResult $r): string => $r->getEndpointName(), $results));
        self::assertSame(['passed', 'passed', 'failed'], array_map(static fn (ApiRunResult $r): string => $r->getOutcome(), [$results[0], $results[1], $results[2]]));
        self::assertSame(500, $results[2]->getResponseStatus());
        self::assertNotNull($results[0]->getHistoryId());
        self::assertSame($history + 6, $this->entityManager()->getRepository(ApiRequestHistory::class)->count([]), 'every request is in the history');

        // One run check per request, source collection_run.
        self::assertSame(6, $this->checks->count());
        self::assertSame([$this->run['json'], $this->run['service'], $this->run['workspace'], 'collection_run'], [$this->checks->runCheck(0)->endpointId, $this->checks->runCheck(0)->serviceId, $this->checks->runCheck(0)->workspaceId, $this->checks->runCheck(0)->source]);
        $completed = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ApiRunCompletedEvent));
        self::assertCount(1, $completed);
        self::assertSame([$run->getId(), 'failed', 6, 4, 2, 'ui'], [$completed[0]->runId, $completed[0]->status, $completed[0]->requests, $completed[0]->passed, $completed[0]->failed, $completed[0]->source]);
        self::assertCount(6, array_filter($this->events, static fn (object $e): bool => $e instanceof ApiRequestExecutedEvent));

        // The report page.
        self::assertStringContainsString('Failed', $crawler->filter('[data-testid="api-studio-run-status"]')->text());
        self::assertCount(6, $crawler->filter('[data-testid="api-studio-run-result"]'));
        self::assertStringContainsString('iteration 2', $crawler->text());

        // Downloads.
        $this->client->request('GET', $this->runsUrl(sprintf('/runs/%d/report.json', (int) $run->getId())));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment; filename="api-studio-run-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        /** @var array{run: array{status: string, requests: int}, results: list<array<string, mixed>>} $json */
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['failed', 6], [$json['run']['status'], $json['run']['requests']]);
        self::assertCount(6, $json['results']);

        $this->client->request('GET', $this->runsUrl(sprintf('/runs/%d/report.xml', (int) $run->getId())));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<testsuite name="Orders" tests="6" failures="2"', (string) $this->client->getResponse()->getContent());
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));

        // The list.
        $crawler = $this->client->request('GET', $this->runsUrl('/runs'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-run-row-status"]'));
    }

    public function testBailStopsAtTheFirstFailure(): void
    {
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $form    = $crawler->filter('form[name="run_form"]')->form(['run_form[iterations]' => '2']);
        $bail    = $form['run_form[bail]'];
        self::assertInstanceOf(ChoiceFormField::class, $bail);
        $bail->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $run = $this->lastRun();
        self::assertSame([RunStatus::Failed, 3, 1], [$run->getStatus(), $run->getRequestCount(), $run->getFailedCount()]);
    }

    public function testAHostRefusalStopsTheRun(): void
    {
        $this->checks->denyCall = 2;
        $crawler                = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());
        $crawler = $this->client->followRedirect();

        $run = $this->lastRun();
        self::assertSame([RunStatus::Denied, 'runs_exhausted', 1], [$run->getStatus(), $run->getDeniedCode(), $run->getRequestCount()]);
        self::assertSame(['passed', 'denied'], array_map(static fn (ApiRunResult $r): string => $r->getOutcome(), $this->results($run)));
        self::assertStringContainsString('A request was not sent: a limit of your account was reached (code runs_exhausted).', $crawler->text());
        self::assertSame(2, $this->checks->count(), 'nothing is asked after the refusal');

        $this->client->request('GET', $this->runsUrl(sprintf('/runs/%d/report.xml', (int) $run->getId())));
        self::assertStringContainsString('skipped="1"', (string) $this->client->getResponse()->getContent());
    }

    public function testRunsRefusedBeforeAnythingIsSent(): void
    {
        // 3 endpoints x 3 iterations = 9 requests > max_requests_per_run 6.
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form(['run_form[iterations]' => '3']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This run would send more than 6 requests.', (string) $this->client->getResponse()->getContent());

        // Past max_iterations: a form error.
        $this->client->submit($this->client->getCrawler()->filter('form[name="run_form"]')->form(['run_form[iterations]' => '4']));
        self::assertResponseStatusCodeSame(422);

        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['empty'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('There is no endpoint to run here. Nothing was sent.', (string) $this->client->getResponse()->getContent());

        self::assertSame(0, $this->checks->count());
        self::assertSame(0, $this->entityManager()->getRepository(ApiRun::class)->count([]));
    }

    public function testAForgedCsrfTokenStartsNoRun(): void
    {
        // Audit ZIC-6: the POST that sends requests needs the form's CSRF token.
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form(['run_form[_token]' => 'forged']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->checks->count(), 'nothing was asked or sent');
        self::assertSame(0, $this->entityManager()->getRepository(ApiRun::class)->count([]));
    }

    public function testAnExceptionInsideTheRunFinishesItAborted(): void
    {
        // Audit ZIC-4: the run is finished failed / aborted, the completed event is dispatched, the exception rethrown.
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(ApiRequestExecutedEvent::class, static function (): void {
            throw new RuntimeException('listener broke');
        });

        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        try {
            $this->client->submit($crawler->filter('form[name="run_form"]')->form());
            self::fail('the exception reaches the caller');
        } catch (RuntimeException $e) {
            self::assertSame('listener broke', $e->getMessage());
        }

        $run = $this->lastRun();
        self::assertSame([RunStatus::Failed, CollectionRunner::CODE_ABORTED, 0], [$run->getStatus(), $run->getDeniedCode(), $run->getRequestCount()]);
        self::assertNotNull($run->getFinishedAt());
        $completed = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ApiRunCompletedEvent));
        self::assertCount(1, $completed);
        self::assertSame([$run->getId(), 'failed'], [$completed[0]->runId, $completed[0]->status]);

        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/runs/%d', (int) $run->getId())));
        self::assertStringContainsString('The run was interrupted by an error and stopped there.', $crawler->filter('[data-testid="api-studio-run-stopped"]')->text());

        // A completed-event listener that fails too never replaces the original exception.
        $dispatcher->addListener(ApiRunCompletedEvent::class, static function (): void {
            throw new RuntimeException('notification broke');
        });
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        try {
            $this->client->submit($crawler->filter('form[name="run_form"]')->form());
            self::fail('the exception reaches the caller');
        } catch (RuntimeException $e) {
            self::assertSame('listener broke', $e->getMessage());
        }
        self::assertSame([RunStatus::Failed, CollectionRunner::CODE_ABORTED], [$this->lastRun()->getStatus(), $this->lastRun()->getDeniedCode()]);
    }

    public function testAnAbortedRunIsFinishedThroughTheConnectionWhenTheEntityManagerClosed(): void
    {
        // Audit ZIH-5: a failed flush closes the entity manager; the row is finished through the connection.
        $manager    = $this->entityManager();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(ApiRequestExecutedEvent::class, static function () use ($manager): void {
            $manager->close();
            throw new RuntimeException('flush broke');
        });

        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        try {
            $this->client->submit($crawler->filter('form[name="run_form"]')->form());
            self::fail('the exception reaches the caller');
        } catch (RuntimeException $e) {
            self::assertSame('flush broke', $e->getMessage());
        }

        self::assertFalse($manager->isOpen());
        $table = $manager->getClassMetadata(ApiRun::class)->getTableName();
        $rows  = $manager->getConnection()->fetchAllAssociative(sprintf('SELECT status, denied_code, finished_at FROM %s', $table));
        self::assertCount(1, $rows);
        self::assertSame(['failed', CollectionRunner::CODE_ABORTED], [$rows[0]['status'], $rows[0]['denied_code']]);
        self::assertNotNull($rows[0]['finished_at']);
        $completed = array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof ApiRunCompletedEvent));
        self::assertSame(['failed'], array_map(static fn (ApiRunCompletedEvent $e): string => $e->status, $completed));

        // Only a running row is finished: one another process finished first keeps its answer.
        $manager->getConnection()->executeStatement(sprintf("UPDATE %s SET status = 'passed', denied_code = NULL", $table));
        $method = new ReflectionMethod(CollectionRunner::class, 'finishClosed');
        $runner = self::getContainer()->get(CollectionRunner::class);
        $run    = $manager->getRepository(ApiRun::class)->findOneBy([]);
        self::assertInstanceOf(ApiRun::class, $run);
        $run->finish(RunStatus::Failed, 0, 0, 0, 0, 0, CollectionRunner::CODE_ABORTED);
        $method->invoke($runner, $run);
        self::assertSame(['passed', null], array_values($manager->getConnection()->fetchAssociative(sprintf('SELECT status, denied_code FROM %s', $table)) ?: []));
    }

    public function testScope(): void
    {
        $this->client->catchExceptions(true);
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());
        $id = (int) $this->lastRun()->getId();

        // Another workspace's service and run: 404.
        $this->client->request('GET', $this->workspaceUrl(sprintf('/services/%d/run', $this->run['service'])));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->workspaceUrl(sprintf('/runs/%d', $id)));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->workspaceUrl(sprintf('/runs/%d/report.json', $id)));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->runsUrl('/runs/999999'));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->runsUrl('/services/999999/run'));
        self::assertResponseStatusCodeSame(404);
        // The other workspace has no run.
        $crawler = $this->client->request('GET', $this->workspaceUrl('/runs'));
        self::assertStringContainsString('No runs yet.', $crawler->text());
    }
}
