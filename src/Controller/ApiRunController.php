<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Controller;

use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Form\RunFormType;
use Nowo\ApiStudioBundle\Repository\ApiFolderRepository;
use Nowo\ApiStudioBundle\Repository\ApiRunRepository;
use Nowo\ApiStudioBundle\Repository\ApiRunResultRepository;
use Nowo\ApiStudioBundle\Repository\ApiServiceRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Nowo\ApiStudioBundle\Runner\RunReport;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\FolderAccess;
use Nowo\ApiStudioBundle\Ui\ApiStudioPages;
use Nowo\UiKitBundle\View\Pagination;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_values;
use function ceil;
use function is_int;
use function max;
use function min;
use function sprintf;

/**
 * Collection runs (1.27.0, spec 004 US2; `runner.enabled`, 404 otherwise):
 *
 * - `start` (`workspace.run`): the run form of a service (optionally one of its folders, which the host folder
 *   checker must let the user run), then the run itself inside the request ({@see CollectionRunner}), then its
 *   report; a run refused before anything was sent re-renders the form 422;
 * - `index`, `show`, `report` (`workspace.view`): the workspace's runs, a run report page, the JSON / JUnit XML
 *   download. With `history.scope: user` a user sees only their own runs unless granted `history.view_all` (another
 *   user's run answers 404).
 */
#[Route(path: '/workspaces/{workspaceId}', name: 'nowo_api_studio_run_')]
final class ApiRunController extends AbstractController
{
    use ApiStudioPageTrait;
    use AuthorizesTrait;

    public function __construct(
        private readonly ApiWorkspaceRepository $workspaceRepository,
        private readonly ApiServiceRepository $serviceRepository,
        private readonly ApiFolderRepository $folderRepository,
        private readonly ApiRunRepository $runRepository,
        private readonly ApiRunResultRepository $resultRepository,
        private readonly CollectionRunner $runner,
        private readonly ?FolderAccess $folderAccess = null,
        private readonly bool $foldersEnabled = false,
        private readonly int $listPageSize = 50,
    ) {
    }

    #[Route('/services/{serviceId}/run', name: 'start', requirements: ['workspaceId' => '\d+', 'serviceId' => '\d+'], methods: ['GET', 'POST'])]
    public function start(Request $request, int $workspaceId, int $serviceId): Response
    {
        $workspace = $this->requireWorkspace($workspaceId, ApiStudioAction::WorkspaceRun);
        $service   = $this->serviceRepository->find($serviceId);
        if (!$service instanceof ApiService || $service->getWorkspace()?->getId() !== $workspace->getId()) {
            throw $this->createNotFoundException('Service not found.');
        }

        $form = $this->createForm(RunFormType::class, ['iterations' => 1, 'bail' => false], [
            'folders'        => $this->runnableFolders($service),
            'environments'   => array_values($workspace->getEnvironments()->toArray()),
            'max_iterations' => $this->runner->maxIterations(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{folder?: ApiFolder|null, environment?: ApiEnvironment|null, iterations?: int|null, bail?: bool|null} $data */
            $data   = $form->getData();
            $folder = $data['folder'] ?? null;
            try {
                $run = $this->runner->run(new RunPlan(
                    service: $service,
                    folder: $folder instanceof ApiFolder ? $this->folderAccess?->requireFolder($folder, ApiStudioAction::WorkspaceRun) ?? $folder : null,
                    environment: $data['environment'] ?? null,
                    iterations: is_int($data['iterations'] ?? null) ? $data['iterations'] : 1,
                    bail: ($data['bail'] ?? false) === true,
                    source: ApiRun::SOURCE_UI,
                    actorId: $this->currentActorId(),
                    checkFolders: true,
                ));

                return $this->redirectToRoute('nowo_api_studio_run_show', ['workspaceId' => $workspaceId, 'id' => $run->getId()]);
            } catch (RunRefusedException $refused) {
                $form->addError(new FormError($this->translate('run.refused.' . $refused->reason, ['%iterations%' => $this->runner->maxIterations(), '%requests%' => $this->runner->maxRequests()])));
            }
        }

        return $this->renderPage('@NowoApiStudioBundle/run/form.html.twig', [
            'page' => $this->pages()->runForm($workspace, $service, $form->createView()),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/runs', name: 'index', requirements: ['workspaceId' => '\d+'], methods: ['GET'])]
    public function index(Request $request, int $workspaceId): Response
    {
        $workspace         = $this->requireWorkspace($workspaceId, ApiStudioAction::WorkspaceView);
        [$onlyOwn, $actor] = $this->runFilter($workspace);
        $total             = $this->runRepository->countRuns($workspace, $onlyOwn, $actor);
        $totalPages        = max(1, (int) ceil($total / $this->listPageSize));
        $page              = min(max(1, $request->query->getInt('page', 1)), $totalPages);

        return $this->renderPage('@NowoApiStudioBundle/run/index.html.twig', [
            'page' => $this->pages()->runIndex(
                $workspace,
                $this->runRepository->findPage($workspace, $onlyOwn, $actor, $page, $this->listPageSize),
                new Pagination($page, $this->listPageSize, $total, $totalPages, $this->studioRoute('nowo_api_studio_run_index'), routeParams: ['workspaceId' => $workspaceId]),
            ),
        ]);
    }

    #[Route('/runs/{id}', name: 'show', requirements: ['workspaceId' => '\d+', 'id' => '\d+'], methods: ['GET'])]
    public function show(int $workspaceId, int $id): Response
    {
        $workspace = $this->requireWorkspace($workspaceId, ApiStudioAction::WorkspaceView);
        $run       = $this->requireRun($workspace, $id);

        return $this->renderPage('@NowoApiStudioBundle/run/show.html.twig', [
            'page'    => $this->pages()->runShow($workspace, $run),
            'run'     => $run,
            'results' => $this->resultRepository->findByRun($run),
        ]);
    }

    #[Route('/runs/{id}/report.{format}', name: 'report', requirements: ['workspaceId' => '\d+', 'id' => '\d+', 'format' => 'json|xml'], methods: ['GET'])]
    public function report(int $workspaceId, int $id, string $format): Response
    {
        $workspace = $this->requireWorkspace($workspaceId, ApiStudioAction::WorkspaceView);
        $run       = $this->requireRun($workspace, $id);
        $results   = $this->resultRepository->findByRun($run);
        $filename  = sprintf('api-studio-run-%d.%s', $id, $format);

        $response = $format === 'json'
            ? new JsonResponse(RunReport::toArray($run, $results))
            : new Response(RunReport::toJunit($run, $results), Response::HTTP_OK, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="%s"', $filename));
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function requireWorkspace(int $workspaceId, ApiStudioAction $action): ApiWorkspace
    {
        if (!$this->runner->isEnabled()) {
            throw $this->createNotFoundException('The runner is not enabled.');
        }

        return $this->authorization()->requireWorkspace($this->workspaceRepository->find($workspaceId), $action);
    }

    private function requireRun(ApiWorkspace $workspace, int $id): ApiRun
    {
        $run = $this->runRepository->find($id);
        if (!$run instanceof ApiRun || $run->getWorkspace()->getId() !== $workspace->getId()) {
            throw $this->createNotFoundException('Run not found.');
        }
        [$onlyOwn, $actor] = $this->runFilter($workspace);
        if ($onlyOwn && ($actor === null || $run->getStartedBy() !== $actor)) {
            throw $this->createNotFoundException('Run not found.');
        }

        return $run;
    }

    /**
     * Whether the user sees only their own runs (`history.scope: user` without `history.view_all`), and their actor id.
     *
     * @return array{0: bool, 1: string|null}
     */
    private function runFilter(ApiWorkspace $workspace): array
    {
        $onlyOwn = $this->historyScope()->isPerUser() && !$this->authorization()->can(ApiStudioAction::HistoryViewAll, $workspace);

        return [$onlyOwn, $this->currentActorId()];
    }

    /**
     * The folders of the service the user may run (folders on), for the run form.
     *
     * @return list<ApiFolder>
     */
    private function runnableFolders(ApiService $service): array
    {
        if (!$this->foldersEnabled) {
            return [];
        }
        $folders = [];
        foreach ($this->folderRepository->findByService($service) as $folder) {
            if (!$this->folderAccess instanceof FolderAccess || $this->folderAccess->can(ApiStudioAction::WorkspaceRun, $folder)) {
                $folders[] = $folder;
            }
        }

        return $folders;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function translate(string $key, array $parameters = []): string
    {
        $translator = $this->container->has('translator') ? $this->container->get('translator') : null;

        return $translator instanceof TranslatorInterface ? $translator->trans($key, $parameters, ApiStudioPages::DOMAIN) : $key;
    }
}
