<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Assertion\AssertionEvaluator;
use Nowo\ApiStudioBundle\Assertion\AssertionResponse;
use Nowo\ApiStudioBundle\Assertion\EndpointAssertions;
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

use function array_intersect;
use function count;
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
 * `runner.max_requests_per_run` and `runner.max_iterations` before anything is written. {@see ApiRunCompletedEvent}
 * once the run row holds its final state. Stateless (worker-safe): every run keeps its state in local variables and
 * its own rows; concurrent runs of the same folder write separate runs and never wait on each other's rows.
 */
final readonly class CollectionRunner
{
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
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->logger?->info('Api Studio collection run started.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'workspace_id' => $workspace->getId(), 'requests' => count($endpoints) * $plan->iterations]);

        $counts     = ['requests' => 0, 'passed' => 0, 'failed' => 0, 'assertions_passed' => 0, 'assertions_failed' => 0];
        $deniedCode = null;
        $sequence   = 0;
        for ($iteration = 1; $iteration <= $plan->iterations && $deniedCode === null; ++$iteration) {
            foreach ($endpoints as $endpoint) {
                $outcome = $this->runOne($run, $plan, $endpoint, ++$sequence, $iteration, $counts);
                if ($outcome instanceof ApiStudioLimitDeniedException) {
                    $deniedCode = $outcome->reason;

                    break;
                }
                if ($plan->bail && $outcome === ApiRunResult::OUTCOME_FAILED) {
                    break 2;
                }
            }
        }

        $status = match (true) {
            $deniedCode !== null                                      => RunStatus::Denied,
            $counts['failed'] > 0 || $counts['assertions_failed'] > 0 => RunStatus::Failed,
            default                                                   => RunStatus::Passed,
        };
        $run->finish($status, $counts['requests'], $counts['passed'], $counts['failed'], $counts['assertions_passed'], $counts['assertions_failed'], $deniedCode);
        $this->entityManager->flush();
        $this->logger?->info('Api Studio collection run finished.', ['bundle' => 'api_studio', 'run_id' => $run->getId(), 'status' => $status->value] + $counts);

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

        return $run;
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
