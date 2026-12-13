<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Command;

use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Repository\ApiFolderRepository;
use Nowo\ApiStudioBundle\Repository\ApiRunResultRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Nowo\ApiStudioBundle\Runner\RunReport;
use Nowo\ApiStudioBundle\Scope\ScopeContext;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiWorkspaceAccessInterface;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenantContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function file_put_contents;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Runs a service (or one of its folders) from the command line (1.27.0, spec 004 FR-TEST-004): the same
 * {@see CollectionRunner} as the studio page, source `cli`, with a cli / json / junit report.
 *
 * Access: the workspace is looked up by its slug in exactly one tenant (`--tenant-type` / `--tenant-id`, tenancy on;
 * exact keys, a look-alike tenant is not it) and one host scope (`--scope`, scopes on; empty = tenant level). With
 * `--as=<actor id>` the run is also checked against the host's permission checker ({@see ApiWorkspaceAccessInterface},
 * `workspace.run`) and recorded with that actor (history, `started_by`, run check, events, host secrets); without it the
 * command runs as the operator (no actor, as the other `nowo:api-studio:*` commands). An unknown workspace and a
 * refused one give the same answer.
 *
 * Exit codes: 0 passed, 1 failed or stopped by the host's run check, 2 refused before anything was sent (invalid
 * options, unknown or refused workspace / service / folder / environment, a limit of the run).
 */
#[AsCommand(
    name: 'nowo:api-studio:run',
    description: 'Run the requests of a service or folder and check their assertions (runner.enabled)',
    aliases: ['api-studio:run'],
)]
final class RunCollectionCommand extends Command
{
    public const EXIT_FAILED  = 1;
    public const EXIT_REFUSED = 2;

    private const REPORTERS = ['cli', 'json', 'junit'];

    public function __construct(
        private readonly CollectionRunner $runner,
        private readonly ApiWorkspaceRepository $workspaces,
        private readonly ApiRunResultRepository $results,
        private readonly ApiFolderRepository $folders,
        private readonly ?ApiStudioTenantContext $tenantContext = null,
        private readonly ?ScopeContext $scopeContext = null,
        private readonly ?ApiWorkspaceAccessInterface $access = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('workspace', InputArgument::REQUIRED, 'Workspace slug')
            ->addOption('service', null, InputOption::VALUE_REQUIRED, 'Service id or slug (required)')
            ->addOption('folder', null, InputOption::VALUE_REQUIRED, 'Folder id of that service (default: the whole service)')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Environment id or slug of the workspace')
            ->addOption('iterations', null, InputOption::VALUE_REQUIRED, 'How many times to run the requests', '1')
            ->addOption('bail', null, InputOption::VALUE_NONE, 'Stop at the first failed request')
            ->addOption('reporter', null, InputOption::VALUE_REQUIRED, 'cli, json or junit', 'cli')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Write the json / junit report to this file instead of the output')
            ->addOption('tenant-type', null, InputOption::VALUE_REQUIRED, 'Tenant type of the workspace (tenancy on; empty with --tenant-id empty: instance tenant)', '')
            ->addOption('tenant-id', null, InputOption::VALUE_REQUIRED, 'Tenant id of the workspace (tenancy on)', '')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'Host scope of the workspace (scopes on; empty: tenant level)', '')
            ->addOption('as', null, InputOption::VALUE_REQUIRED, 'Opaque actor id to check (workspace.run) and record the run with');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->runner->isEnabled()) {
            $io->error('Collection runs are not enabled (nowo_api_studio.runner.enabled: false).');

            return self::EXIT_REFUSED;
        }

        $reporter   = (string) $input->getOption('reporter');
        $iterations = (string) $input->getOption('iterations');
        $actor      = $input->getOption('as');
        if (!in_array($reporter, self::REPORTERS, true)) {
            $io->error('--reporter must be cli, json or junit.');

            return self::EXIT_REFUSED;
        }
        if (preg_match('/^[1-9]\d{0,5}$/D', $iterations) !== 1) {
            $io->error('--iterations must be a positive integer.');

            return self::EXIT_REFUSED;
        }
        if ($actor !== null && (!is_string($actor) || preg_match('/^[\x21-\x7E]{1,64}$/D', $actor) !== 1)) {
            $io->error('--as must be an opaque actor id (1-64 printable ASCII characters, no spaces).');

            return self::EXIT_REFUSED;
        }

        $tenant = new ApiStudioTenant((string) $input->getOption('tenant-type'), (string) $input->getOption('tenant-id'));
        $scope  = (string) $input->getOption('scope');
        if ($scope !== '' && preg_match(WorkspaceScope::PATTERN, $scope) !== 1) {
            $io->error('--scope is not a valid scope value.');

            return self::EXIT_REFUSED;
        }
        $hostScope = WorkspaceScope::fromStored($scope);

        $work = function () use ($io, $input, $output, $tenant, $scope, $actor, $reporter, $iterations): int {
            $workspace = $this->workspace((string) $input->getArgument('workspace'), $tenant, $scope);
            if (!$workspace instanceof ApiWorkspace || (is_string($actor) && !$this->granted($actor, $tenant, (int) $workspace->getId()))) {
                $io->error('Workspace not found (or not allowed).');

                return self::EXIT_REFUSED;
            }

            $service = $this->service($workspace, $input->getOption('service'));
            if (!$service instanceof ApiService) {
                $io->error('Service not found in this workspace (--service is required: id or slug).');

                return self::EXIT_REFUSED;
            }
            $folder = null;
            if ($input->getOption('folder') !== null) {
                $folder = $this->folder($service, $input->getOption('folder'));
                if (!$folder instanceof ApiFolder) {
                    $io->error('Folder not found in this service.');

                    return self::EXIT_REFUSED;
                }
            }
            $environment = null;
            if ($input->getOption('environment') !== null) {
                $environment = $this->environment($workspace, $input->getOption('environment'));
                if (!$environment instanceof ApiEnvironment) {
                    $io->error('Environment not found in this workspace.');

                    return self::EXIT_REFUSED;
                }
            }

            try {
                $run = $this->runner->run(new RunPlan(
                    service: $service,
                    folder: $folder,
                    environment: $environment,
                    iterations: (int) $iterations,
                    bail: $input->getOption('bail') === true,
                    source: ApiRun::SOURCE_CLI,
                    actorId: is_string($actor) ? $actor : null,
                ));
            } catch (RunRefusedException $refused) {
                $io->error($refused->reason === RunRefusedException::TOO_MANY_RUNNING
                    ? 'The run was refused before anything was sent (too_many_running): too many runs of this actor are running in the workspace (runner.max_concurrent_runs).'
                    : sprintf('The run was refused before anything was sent (%s): at most %d iteration(s) and %d request(s) per run.', $refused->reason, $this->runner->maxIterations(), $this->runner->maxRequests()));

                return self::EXIT_REFUSED;
            }

            $this->report($io, $output, $run, $reporter, $input->getOption('output'));

            return $run->getStatus() === RunStatus::Passed ? Command::SUCCESS : self::EXIT_FAILED;
        };

        $scoped = fn (): int => $this->scopeContext instanceof ScopeContext && $this->scopeContext->isEnabled() ? $this->scopeContext->runAs($hostScope, $work) : $work();

        return $this->tenantContext instanceof ApiStudioTenantContext && $this->tenantContext->isEnabled() ? $this->tenantContext->runAs($tenant, $scoped) : $scoped();
    }

    private function report(SymfonyStyle $io, OutputInterface $output, ApiRun $run, string $reporter, mixed $file): void
    {
        $results = $this->results->findByRun($run);
        if ($reporter === 'cli') {
            $io->table(
                ['#', 'Request', 'Result', 'Status', 'ms', 'Assertions'],
                array_map(static function ($result): array {
                    $assertions = $result->getAssertions();
                    $failed     = count(array_filter($assertions, static fn (array $a): bool => ($a['passed'] ?? false) !== true));

                    return [$result->getSequence(), $result->getMethod() . ' ' . $result->getEndpointName(), $result->getOutcome(), $result->getResponseStatus() ?? '-', $result->getDurationMs(), $assertions === [] ? '-' : sprintf('%d/%d', count($assertions) - $failed, count($assertions))];
                }, $results),
            );
            $summary = sprintf('Run #%d %s: %d request(s), %d passed, %d failed; assertions %d passed, %d failed.', (int) $run->getId(), $run->getStatus()->value, $run->getRequestCount(), $run->getPassedCount(), $run->getFailedCount(), $run->getAssertionsPassed(), $run->getAssertionsFailed());
            match ($run->getStatus()) {
                RunStatus::Passed => $io->success($summary),
                RunStatus::Denied => $io->error($summary . sprintf(' Stopped: a request was not sent, a limit of the account was reached (%s).', (string) $run->getDeniedCode())),
                // 1.28.0: a failed run stopped by runner.max_run_seconds carries its code.
                default => $io->error($summary . ($run->getDeniedCode() !== null ? sprintf(' Stopped (%s).', $run->getDeniedCode()) : '')),
            };

            return;
        }

        $content = $reporter === 'json'
            ? json_encode(RunReport::toArray($run, $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : RunReport::toJunit($run, $results);
        if (is_string($file) && $file !== '') {
            if (@file_put_contents($file, $content) === false) {
                $io->error(sprintf('The report could not be written to %s.', $file));

                return;
            }
            $io->note(sprintf('Run #%d %s: report written to %s.', (int) $run->getId(), $run->getStatus()->value, $file));

            return;
        }
        $output->writeln($content, OutputInterface::OUTPUT_RAW);
    }

    /**
     * The workspace with this slug in exactly $tenant and $scope (exact keys after the SQL match).
     */
    private function workspace(string $slug, ApiStudioTenant $tenant, string $scope): ?ApiWorkspace
    {
        $tenancy = $this->tenantContext?->isEnabled() === true;
        $scopes  = $this->scopeContext?->isEnabled() === true;
        $matches = array_values(array_filter(
            $this->workspaces->findBy(['slug' => $slug]),
            static fn (ApiWorkspace $w): bool => $w->getSlug() === $slug
                && (!$tenancy || $w->getTenant()->equals($tenant))
                && (!$scopes || $w->getScopeKey() === $scope),
        ));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * The host's answer for `workspace.run` ({@see ApiWorkspaceAccessInterface}: the bundle's implementation turns any
     * failure into a refusal; an exception of another implementation aborts the command before anything is sent).
     */
    private function granted(string $actor, ApiStudioTenant $tenant, int $workspaceId): bool
    {
        return $this->access instanceof ApiWorkspaceAccessInterface && $this->access->isGranted($actor, ApiStudioAction::WorkspaceRun, $tenant, $workspaceId);
    }

    private function service(ApiWorkspace $workspace, mixed $value): ?ApiService
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        foreach ($workspace->getServices() as $service) {
            if (ctype_digit($value) ? $service->getId() === (int) $value : $service->getSlug() === $value) {
                return $service;
            }
        }

        return null;
    }

    private function folder(ApiService $service, mixed $value): ?ApiFolder
    {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        foreach ($this->folders->findByService($service) as $folder) {
            if ($folder->getId() === (int) $value) {
                return $folder;
            }
        }

        return null;
    }

    private function environment(ApiWorkspace $workspace, mixed $value): ?ApiEnvironment
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        foreach ($workspace->getEnvironments() as $environment) {
            if (ctype_digit($value) ? $environment->getId() === (int) $value : $environment->getSlug() === $value) {
                return $environment;
            }
        }

        return null;
    }
}
