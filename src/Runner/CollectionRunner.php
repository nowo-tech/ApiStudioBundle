<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Assertion\AssertionEvaluator;
use Nowo\ApiStudioBundle\Assertion\AssertionResponse;
use Nowo\ApiStudioBundle\Assertion\EndpointAssertions;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioWriteUnit;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\AuthType;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Event\ApiRequestExecutedEvent;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiRunCompletedEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Repository\ApiFolderRepository;
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;
use Nowo\ApiStudioBundle\Secret\RequestOrigin;
use Nowo\ApiStudioBundle\Secret\SecretForms;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiStudioHistoryScope;
use Nowo\ApiStudioBundle\Security\FolderAccess;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\ExecutionRecorder;
use Nowo\ApiStudioBundle\Service\FolderInheritanceResolver;
use Nowo\ApiStudioBundle\Service\HostSecretResolver;
use Nowo\ApiStudioBundle\Service\RequestExecutor;
use Nowo\ApiStudioBundle\Service\VariableResolver;
use Nowo\ApiStudioBundle\Service\VariableSyntax;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_intersect;
use function count;
use function hrtime;
use function preg_match_all;
use function rtrim;
use function usort;

/**
 * The collection runner (1.27.0, spec 004 FR-TEST-003): sends the endpoints of a service or a folder in tree order,
 * N times, one after the other, through exactly the console's path:
 *
 * 1. the host folder checker (studio pages: endpoints of hidden folders are left out of the run, those the user may
 *    not run are reported `skipped`);
 * 2. the host's run check {@see ApiRequestRunCheckEvent} (`collection_run`), once per request, after the run was
 *    authorised and validated and before any secret is resolved: a refusal stops the run there (status `denied`,
 *    the listener's code logged and kept on the run, shown with the generic limit message as the console does);
 * 3. host secrets resolved per request for the run's actor, bound to the request origin (as the console);
 * 4. {@see RequestExecutor} (SSRF guard, allow-list, `NoPrivateNetworkHttpClient`, the host's HTTP client, size cap,
 *    timeout, no redirects with host secrets);
 * 5. {@see ExecutionRecorder} (history row with the actor, secret values masked), {@see ApiRequestExecutedEvent};
 * 6. the endpoint's assertions on the masked answer; the result row (masked excerpts only).
 *
 * Scripts are not run (pre / post request scripts need the browser or the server runner). Bounded by
 * `runner.max_requests_per_run` and `runner.max_iterations` before anything is written; since 1.28.0 (audit ZIC-3),
 * optionally, by `runner.max_concurrent_runs` (running runs of the actor in the workspace, counted under the workspace
 * row lock with the insert of the new run) and `runner.max_run_seconds` (checked before each request: past it the run
 * stops and finishes `failed` with the code {@see self::CODE_TIME_LIMIT}). An exception inside the run (1.28.0, audit
 * ZIC-4) finishes it `failed` with the code {@see self::CODE_ABORTED} while the entity manager is open, dispatches the
 * completed event and is rethrown. {@see ApiRunCompletedEvent} once the run row holds its final state.
 *
 * Stateless (worker-safe): every run keeps its state in local variables and its own rows; concurrent runs of the same
 * folder write separate runs and never wait on each other's rows (only the concurrent-run count, when enabled, takes
 * the workspace row lock for the count and the insert of the run row).
 */
final readonly class CollectionRunner
{
    /** Code of a run stopped by `runner.max_run_seconds` (status `failed`). */
    public const CODE_TIME_LIMIT = 'time_limit';

    /** Code of a run an exception interrupted (status `failed`). */
    public const CODE_ABORTED = 'aborted';

    /** Without `runner.max_run_seconds`, a running row older than this is a dead process, not a running run. */
    private const STALE_RUN_SECONDS = 3600;

    /** With `runner.max_run_seconds`, the margin of the last request's own timeout before a running row is dead. */
    private const STALE_MARGIN_SECONDS = 300;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RequestExecutor $executor,
        private ExecutionRecorder $recorder,
        private EndpointAssertions $assertions,
        private ApiStudioLimitGuard $limits,
        private ApiFolderRepository $folders,
        private ?HostSecretResolver $hostSecrets = null,
        private ?FolderAccess $folderAccess = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LoggerInterface $logger = null,
        private ?ApiStudioHistoryScope $historyScope = null,
        private bool $enabled = false,
        private int $maxRequests = 200,
        private int $maxIterations = 10,
        /** 1.28.0: most running runs per actor and workspace; null = no limit. */
        private ?int $maxConcurrentRuns = null,
        /** 1.28.0: wall-clock seconds of one run; null = no limit. */
        private ?int $maxRunSeconds = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function maxIterations(): int
    {
        return $this->maxIterations;
    }

    public function maxRequests(): int
    {
        return $this->maxRequests;
    }

    /**
     * The endpoints a run of `$service` (or of `$folder` and its subfolders) sends, in tree order: at each level the
     * endpoints (sort order, name), then the subfolders (sort order, name). Disabled endpoints are left out, and with
     * `$checkFolders` the endpoints of folders the user may not see.
     *
     * @return list<ApiEndpoint>
     */
    public function endpoints(ApiService $service, ?ApiFolder $folder = null, bool $checkFolders = false): array
    {
        $byParent    = [];
        $needFolders = $folder instanceof ApiFolder;
        foreach ($service->getEndpoints() as $endpoint) {
            if ($endpoint->isEnabled()) {
                $parent                                          = $endpoint->getFolder();
                $needFolders                                     = $needFolders || $parent instanceof ApiFolder;
                $byParent[$parent?->getId() ?? 0]['endpoints'][] = $endpoint;
            }
        }
        // Folders exist only with folders.enabled (an endpoint has no folder otherwise).
        if ($needFolders) {
            foreach ($this->folders->findByService($service) as $candidate) {
                $byParent[$candidate->getParent()?->getId() ?? 0]['folders'][] = $candidate;
            }
        }

        $ordered = [];
        $this->collect($byParent, $folder?->getId() ?? 0, $ordered);
        if (!$checkFolders || !$this->folderAccess instanceof FolderAccess) {
            return $ordered;
        }

        $visible = [];
        foreach ($ordered as $endpoint) {
            if ($this->folderAccess->canEndpoint(ApiStudioAction::WorkspaceView, $endpoint)) {
                $visible[] = $endpoint;
            }
        }

        return $visible;
    }

    /**
     * Runs `$plan` and returns its run (finished).
     *
     * @throws RunRefusedException when the run is refused before anything is written or sent
     * @throws Throwable what interrupted the run, after the run was finished `failed` / {@see self::CODE_ABORTED}
     */
    public function run(RunPlan $plan): ApiRun
    {
        $service   = $plan->service;
        $workspace = $service->getWorkspace();
        if (!$this->enabled) {
            throw new RunRefusedException(RunRefusedException::DISABLED);
        }
        if (!$workspace instanceof ApiWorkspace || ($plan->environment instanceof ApiEnvironment && $plan->environment->getWorkspace() !== $workspace)) {
            // Never resolve another workspace's variables or secrets into this service's requests.
            throw new RunRefusedException(RunRefusedException::ENVIRONMENT);
        }
        if ($plan->iterations < 1 || $plan->iterations > $this->maxIterations) {
            throw new RunRefusedException(RunRefusedException::TOO_MANY_ITERATIONS);
        }
        $endpoints = $this->endpoints($service, $plan->folder, $plan->checkFolders);
        if ($endpoints === []) {
            throw new RunRefusedException(RunRefusedException::NOTHING_TO_RUN);
        }
        if (count($endpoints) * $plan->iterations > $this->maxRequests) {
            throw new RunRefusedException(RunRefusedException::TOO_MANY_REQUESTS);
        }

        $run = new ApiRun($workspace, self::targetName($service, $plan->folder), $plan->source, $plan->iterations);
        $run->setService($service)
            ->setFolderId($plan->folder?->getId())
            ->setEnvironment($plan->environment?->getId(), $plan->environment?->getName())
            ->setStartedBy($plan->actorId);
        $this->start($run, $workspace, $plan->actorId);
        $this->logger?->info('Api Studio collection run started.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'workspace_id' => $workspace->getId(), 'requests' => count($endpoints) * $plan->iterations]);

        $counts   = ['requests' => 0, 'passed' => 0, 'failed' => 0, 'assertions_passed' => 0, 'assertions_failed' => 0];
        $deadline = $this->maxRunSeconds !== null ? (int) hrtime(true) + $this->maxRunSeconds * 1_000_000_000 : null;
        try {
            [$status, $code] = $this->loop($run, $plan, $endpoints, $deadline, $counts);
            $run->finish($status, $counts['requests'], $counts['passed'], $counts['failed'], $counts['assertions_passed'], $counts['assertions_failed'], $code);
            $this->entityManager->flush();
        } catch (Throwable $e) {
            $this->abort($run, $plan, $counts, $e);

            throw $e;
        }
        $this->logger?->info('Api Studio collection run finished.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'status' => $status->value] + $counts);
        $this->completed($run, $plan, $status, $counts);

        return $run;
    }

    /**
     * The requests of the run, in order, until the end, a refusal of the run check, the first failure with `bail` or
     * the run's deadline.
     *
     * @param list<ApiEndpoint> $endpoints
     * @param array{requests: int, passed: int, failed: int, assertions_passed: int, assertions_failed: int} $counts
     *
     * @return array{0: RunStatus, 1: string|null} the final status and its code
     */
    private function loop(ApiRun $run, RunPlan $plan, array $endpoints, ?int $deadline, array &$counts): array
    {
        $code     = null;
        $denied   = false;
        $sequence = 0;
        for ($iteration = 1; $iteration <= $plan->iterations && $code === null; ++$iteration) {
            foreach ($endpoints as $endpoint) {
                if ($deadline !== null && hrtime(true) > $deadline) {
                    $code = self::CODE_TIME_LIMIT;
                    $this->logger?->notice('Api Studio collection run stopped: runner.max_run_seconds reached.', ['bundle' => 'api_studio', 'run_id' => $run->getId()]);

                    break;
                }
                $outcome = $this->runOne($run, $plan, $endpoint, ++$sequence, $iteration, $counts);
                if ($outcome instanceof ApiStudioLimitDeniedException) {
                    $code   = $outcome->reason;
                    $denied = true;

                    break;
                }
                if ($plan->bail && $outcome === ApiRunResult::OUTCOME_FAILED) {
                    break 2;
                }
            }
        }

        $status = match (true) {
            $denied                                                                     => RunStatus::Denied,
            $code !== null || $counts['failed'] > 0 || $counts['assertions_failed'] > 0 => RunStatus::Failed,
            default                                                                     => RunStatus::Passed,
        };

        return [$status, $code];
    }

    /**
     * Persists the new run row. With `runner.max_concurrent_runs`, the actor's running runs of the workspace are
     * counted under the workspace row lock and the row is inserted in the same transaction (two starts cannot pass the
     * limit; REQ-RUNTIME-003).
     *
     * @throws RunRefusedException {@see RunRefusedException::TOO_MANY_RUNNING}
     */
    private function start(ApiRun $run, ApiWorkspace $workspace, ?string $actorId): void
    {
        $this->entityManager->persist($run);
        $maxConcurrentRuns = $this->maxConcurrentRuns;
        if ($maxConcurrentRuns === null) {
            $this->entityManager->flush();

            return;
        }

        try {
            // One transaction (lost-savepoint safe, original failure rethrown): the lock, the count, the insert.
            ApiStudioWriteUnit::run($this->entityManager, function () use ($workspace, $actorId, $maxConcurrentRuns): void {
                $this->entityManager->lock($workspace, LockMode::PESSIMISTIC_WRITE);
                if ($this->countRunning($workspace, $actorId) >= $maxConcurrentRuns) {
                    throw new RunRefusedException(RunRefusedException::TOO_MANY_RUNNING);
                }
            }, true);
        } catch (Throwable $e) {
            // Nothing of a refused or failed start stays in the unit of work.
            $this->entityManager->detach($run);

            throw $e;
        }
    }

    /**
     * Running runs of `$actorId` (anonymous runs together) in the workspace, started recently enough to be alive.
     */
    private function countRunning(ApiWorkspace $workspace, ?string $actorId): int
    {
        $alive   = $this->maxRunSeconds !== null ? $this->maxRunSeconds + self::STALE_MARGIN_SECONDS : self::STALE_RUN_SECONDS;
        $builder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ApiRun::class, 'r')
            ->where('r.workspace = :workspace')
            ->andWhere('r.status = :running')
            ->andWhere('r.startedAt > :since')
            ->setParameter('workspace', $workspace)
            ->setParameter('running', RunStatus::Running->value)
            ->setParameter('since', new DateTimeImmutable('-' . $alive . ' seconds'), 'datetime_immutable');
        if ($actorId === null) {
            $builder->andWhere('r.startedBy IS NULL');
        } else {
            $builder->andWhere('r.startedBy = :actor')->setParameter('actor', $actorId);
        }

        return (int) $builder->getQuery()->getSingleScalarResult();
    }

    /**
     * An exception interrupted the run (audit ZIC-4): the run is finished `failed` / {@see self::CODE_ABORTED} with
     * the counts so far while the entity manager is still open, and the completed event is dispatched. Nothing here
     * replaces the original exception (the caller rethrows it).
     *
     * @param array{requests: int, passed: int, failed: int, assertions_passed: int, assertions_failed: int} $counts
     */
    private function abort(ApiRun $run, RunPlan $plan, array $counts, Throwable $cause): void
    {
        $this->logger?->error('Api Studio collection run aborted by an exception.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'exception' => $cause::class]);
        try {
            $run->finish(RunStatus::Failed, $counts['requests'], $counts['passed'], $counts['failed'], $counts['assertions_passed'], $counts['assertions_failed'], self::CODE_ABORTED);
            if ($this->entityManager->isOpen()) {
                $this->entityManager->flush();
            } else {
                $this->finishClosed($run);
            }
            $this->completed($run, $plan, RunStatus::Failed, $counts);
        } catch (Throwable $secondary) {
            $this->logger?->error('Api Studio collection run: the aborted run could not be finished.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'exception' => $secondary::class]);
        }
    }

    /**
     * 1.28.0 (audit ZIH-5): the exception closed the entity manager (a failed flush), the row is finished through the
     * connection instead, only while it is still running (no other process finished it). Inside a host transaction
     * that rolls back, the update rolls back with it: the row then stays running and stops counting against
     * `runner.max_concurrent_runs` after the stale window.
     */
    private function finishClosed(ApiRun $run): void
    {
        $metadata = $this->entityManager->getClassMetadata(ApiRun::class);
        $values   = [];
        $types    = [];
        foreach (['status' => $run->getStatus()->value, 'requestCount' => $run->getRequestCount(), 'passedCount' => $run->getPassedCount(), 'failedCount' => $run->getFailedCount(), 'assertionsPassed' => $run->getAssertionsPassed(), 'assertionsFailed' => $run->getAssertionsFailed(), 'deniedCode' => $run->getDeniedCode(), 'finishedAt' => $run->getFinishedAt()] as $field => $value) {
            $column          = $metadata->getColumnName($field);
            $values[$column] = $value;
            $types[$column]  = $metadata->getTypeOfField($field) ?? 'string';
        }
        $types[$metadata->getColumnName('id')] = $metadata->getTypeOfField('id') ?? 'integer';

        $this->entityManager->getConnection()->update(
            $metadata->getTableName(),
            $values,
            [$metadata->getColumnName('id') => $run->getId(), $metadata->getColumnName('status') => RunStatus::Running->value],
            $types,
        );
    }

    /**
     * @param array{requests: int, passed: int, failed: int, assertions_passed: int, assertions_failed: int} $counts
     */
    private function completed(ApiRun $run, RunPlan $plan, RunStatus $status, array $counts): void
    {
        $workspace = $run->getWorkspace();
        $service   = $plan->service;
        $this->dispatcher?->dispatch(new ApiRunCompletedEvent(
            runId: (int) $run->getId(),
            workspaceId: (int) $workspace->getId(),
            tenant: $workspace->getTenant(),
            serviceId: $service->getId(),
            folderId: $plan->folder?->getId(),
            environmentId: $plan->environment?->getId(),
            source: $plan->source,
            status: $status->value,
            requests: $counts['requests'],
            passed: $counts['passed'],
            failed: $counts['failed'],
            assertionsPassed: $counts['assertions_passed'],
            assertionsFailed: $counts['assertions_failed'],
            actorId: $plan->actorId,
        ));
    }

    /**
     * One request of the run: its result row, and the counts moved on.
     *
     * @param array{requests: int, passed: int, failed: int, assertions_passed: int, assertions_failed: int} $counts
     *
     * @return ApiStudioLimitDeniedException|string the outcome, or the refusal of the run check (the run stops)
     */
    private function runOne(ApiRun $run, RunPlan $plan, ApiEndpoint $endpoint, int $sequence, int $iteration, array &$counts): string|ApiStudioLimitDeniedException
    {
        $method = $endpoint->getMethod()->value;
        if ($plan->checkFolders && $this->folderAccess instanceof FolderAccess && !$this->folderAccess->canEndpoint(ApiStudioAction::WorkspaceRun, $endpoint)) {
            $this->store(new ApiRunResult($run, $sequence, $iteration, $endpoint->getId(), $endpoint->getName(), $method, ApiRunResult::OUTCOME_SKIPPED));

            return ApiRunResult::OUTCOME_SKIPPED;
        }

        // The host's run check: once per request, before anything is resolved or sent (same point as the console).
        try {
            $workspace = $plan->service->getWorkspace();
            $this->limits->checkRequestRunFor(new ScriptRunTarget(
                (int) $endpoint->getId(),
                $plan->service->getId(),
                $workspace?->getId(),
                $workspace?->getTenant() ?? ApiStudioTenant::instance(),
                $plan->actorId,
            ), ApiRequestRunCheckEvent::SOURCE_COLLECTION_RUN);
        } catch (ApiStudioLimitDeniedException $denied) {
            $this->logger?->notice('Api Studio collection run stopped: the run check refused a request.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'endpoint_id' => $endpoint->getId(), 'reason' => $denied->reason]);
            $this->store(new ApiRunResult($run, $sequence, $iteration, $endpoint->getId(), $endpoint->getName(), $method, ApiRunResult::OUTCOME_DENIED));

            return $denied;
        }

        $environment                                          = $plan->environment;
        $service                                              = $plan->service;
        [$variables, $hostSecretValues, $unresolved, $origin] = $this->hostSecrets($service, $endpoint, $environment, $plan->actorId);

        $result = $this->executor->execute(
            $endpoint,
            $environment,
            variables: $variables,
            unresolvedSecrets: $unresolved,
            redactValues: $hostSecretValues,
            hostSecretOrigin: $origin,
        );

        [$authNames, $secretValues] = ExecutionRecorder::redactionHints($endpoint, $environment);
        $secretValues               = [...$secretValues, ...$hostSecretValues];
        $recorded                   = $this->recorder->record($endpoint, $environment, $result, $authNames, $secretValues, $hostSecretValues, $this->historyScope?->isPerUser() === true ? $plan->actorId : null);

        $this->dispatcher?->dispatch(new ApiRequestExecutedEvent(
            endpointId: (int) $endpoint->getId(),
            serviceId: $service->getId(),
            workspaceId: $service->getWorkspace()?->getId(),
            environmentId: $environment?->getId(),
            historyId: $recorded->historyId,
            method: $result->requestMethod,
            host: $recorded->host,
            statusCode: $result->responseStatus,
            durationMs: $result->durationMs,
            success: $result->success,
            actorId: $plan->actorId,
        ));

        $assertions                            = $this->assertions->evaluateFor($endpoint, AssertionResponse::fromRecorded($result, $recorded), $secretValues) ?? [];
        [$passedAssertions, $failedAssertions] = AssertionEvaluator::counts($assertions);
        // With assertions, they decide (a 404 may be the expected answer); without, the transport and the status do.
        $passed  = $assertions !== [] ? $result->responseStatus !== null && $failedAssertions === 0 : $result->success;
        $outcome = $passed ? ApiRunResult::OUTCOME_PASSED : ApiRunResult::OUTCOME_FAILED;

        $row = new ApiRunResult($run, $sequence, $iteration, $endpoint->getId(), $endpoint->getName(), $result->requestMethod, $outcome, $assertions);
        $row->setResponse($result->responseStatus, $result->durationMs, $recorded->errorMessage, $recorded->historyId);
        $this->store($row);

        ++$counts['requests'];
        ++$counts[$passed ? 'passed' : 'failed'];
        $counts['assertions_passed'] += $passedAssertions;
        $counts['assertions_failed'] += $failedAssertions;

        return $outcome;
    }

    /**
     * The variables of the request and the host secrets resolved for it, as the console does without overrides
     * (QE-B-M1: bound to the origin the base URL resolves to, null when the base URL itself uses a host secret).
     *
     * @return array{0: array<string, string>, 1: list<string>, 2: list<string>, 3: string|null}
     */
    private function hostSecrets(ApiService $service, ApiEndpoint $endpoint, ?ApiEnvironment $environment, ?string $actorId): array
    {
        $variables = $environment?->getVariableMap() ?? [];
        $workspace = $service->getWorkspace();
        if (!$environment instanceof ApiEnvironment || !$workspace instanceof ApiWorkspace || !$this->hostSecrets instanceof HostSecretResolver || !$this->hostSecrets->isEnabled()) {
            return [$variables, [], [], null];
        }

        $hostKeys = $this->hostSecrets->referenceKeys($environment, []);
        $resolver = new VariableResolver();
        $baseUrl  = $service->getBaseUrl();
        preg_match_all(VariableSyntax::PLACEHOLDER_PATTERN, $baseUrl, $matches);
        $origin     = array_intersect($hostKeys, $matches[1]) === [] ? RequestOrigin::of(rtrim($resolver->resolve($baseUrl, $variables), '/')) : null;
        $resolution = $this->hostSecrets->resolve($environment, $workspace, $variables, [], $actorId, $origin);
        if ($resolution->values === []) {
            return [$resolution->variables, [], $resolution->unresolvedKeys, null];
        }

        $auth      = FolderInheritanceResolver::auth($service, $endpoint);
        $basicUser = $auth['type'] === AuthType::Basic ? $resolver->resolve((string) ($auth['config']['username'] ?? ''), $resolution->variables) : null;

        return [$resolution->variables, SecretForms::expand($resolution->values, $basicUser), $resolution->unresolvedKeys, $origin];
    }

    private function store(ApiRunResult $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        // Results are never read back during the run: keep the manager's identity map flat (long runs, worker mode).
        $this->entityManager->detach($row);
    }

    /**
     * @param array<int, array{endpoints?: list<ApiEndpoint>, folders?: list<ApiFolder>}> $byParent
     * @param list<ApiEndpoint> $ordered
     */
    private function collect(array $byParent, int $parentId, array &$ordered): void
    {
        $endpoints = $byParent[$parentId]['endpoints'] ?? [];
        usort($endpoints, static fn (ApiEndpoint $a, ApiEndpoint $b): int => [$a->getSortOrder(), $a->getName(), $a->getId()] <=> [$b->getSortOrder(), $b->getName(), $b->getId()]);
        foreach ($endpoints as $endpoint) {
            $ordered[] = $endpoint;
        }
        foreach ($byParent[$parentId]['folders'] ?? [] as $child) {
            $this->collect($byParent, (int) $child->getId(), $ordered);
        }
    }

    private static function targetName(ApiService $service, ?ApiFolder $folder): string
    {
        $name = $service->getName();
        foreach ($folder?->getPath() ?? [] as $node) {
            $name .= ' / ' . $node->getName();
        }

        return $name;
    }
}
