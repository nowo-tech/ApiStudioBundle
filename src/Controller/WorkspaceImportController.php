<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ApiStudioBundle\Doctrine\NewWorkspaceImportUnit;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceImportUnit;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceSlugExhaustedException;
use Nowo\ApiStudioBundle\Doctrine\WorkspaceSlugRaceException;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiStudioResourceChangedEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceCreatedCommittedEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceCreatedEvent;
use Nowo\ApiStudioBundle\EventListener\ConcurrencyConflictSubscriber;
use Nowo\ApiStudioBundle\Form\ImportFileFormType;
use Nowo\ApiStudioBundle\Model\ImportResult;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\ImportExport\OpenApiImporter;
use Nowo\ApiStudioBundle\Service\WorkspaceEnvironmentInitializer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Import of an OpenAPI 3.x / Swagger 2.0 document without a workspace (1.29): the page creates a workspace named after
 * the document's `info.title` and imports the document into it, atomically ({@see NewWorkspaceImportUnit}).
 *
 * Gates: `workspace.create` (route action, the access subscriber), then — once the workspace row exists inside the
 * transaction, after {@see ApiWorkspaceCreatedEvent} — `workspace.import` on it (403, rolled back). The same host
 * hooks as both pages run: the created events of the creation page, ApiServiceCreateCheckEvent of the imports
 * (refused: the import page again, 422, nothing kept). The document passes the same form (file type, 8 MB) and parser
 * (node budget, root key) as the workspace imports; an invalid one is refused before anything is written. Stateless
 * (worker-safe): everything lives in the request.
 */
#[Route(path: '/workspaces', name: 'nowo_api_studio_io_')]
final class WorkspaceImportController extends AbstractController
{
    use ApiStudioPageTrait;
    use AuthorizesTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OpenApiImporter $openApiImporter,
        private readonly WorkspaceEnvironmentInitializer $environmentInitializer,
        private readonly ?ApiStudioLimitGuard $limits = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[Route('/import/openapi', name: 'import_openapi_new', methods: ['GET', 'POST'])]
    public function importOpenApiNew(Request $request): Response
    {
        $form = $this->createForm(ImportFileFormType::class, null, [
            'import_kind'            => 'openapi',
            'allowed_extensions'     => ['json', 'yaml', 'yml'],
            'show_mode'              => false,
            'show_postman_variables' => false,
        ]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->importPage($form, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        }

        /** @var UploadedFile $file */
        $file = $form->get('file')->getData();
        try {
            $document = $this->openApiImporter->parse($file->getContent(), $file->getClientOriginalName());
        } catch (InvalidArgumentException) {
            // Not JSON / YAML, over the node budget or not an OpenAPI / Swagger document: nothing was written.
            $this->flash('error', 'import.error');

            return $this->importPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $authorization = $this->authorization();
        $tenant        = $authorization->tenant();
        $workspace     = (new ApiWorkspace(OpenApiImporter::workspaceName($document), ''))->assignTenant($tenant)->assignScope($authorization->hostScope());
        $this->environmentInitializer->initialize($workspace);
        $actorId = $this->currentActorId();

        try {
            $result = NewWorkspaceImportUnit::run(
                $this->entityManager,
                $workspace,
                function () use ($workspace, $tenant, $actorId): void {
                    // The creation page's event, inside the transaction: a host listener writes atomically with it.
                    $this->dispatchEvent(new ApiWorkspaceCreatedEvent($workspace, $tenant, $this->authorization()->user(), $actorId, $workspace->getScope()?->value));
                    // The visible ids read before the workspace existed do not list it.
                    $this->authorization()->forgetScope();
                    if (!$this->authorization()->can(ApiStudioAction::WorkspaceImport, $workspace)) {
                        throw new AccessDeniedHttpException('Api Studio: "workspace.import" is not allowed on the new workspace.');
                    }
                },
                fn (): ImportResult => $this->openApiImporter->importDocument($workspace, $document),
                $this->limits?->asksChecks() === true,
            );
        } catch (HttpExceptionInterface $refused) {
            throw $refused;
        } catch (ApiStudioLimitDeniedException $denied) {
            $this->flash('error', $denied->messageKey());

            return $this->importPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WorkspaceSlugExhaustedException) {
            // Every slug for this name is taken in the tenant / scope: the same request would fail again.
            $this->flash('error', 'import.error.slug_exhausted');

            return $this->importPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            // A lock conflict, or another request that took the same slug meanwhile: nothing was committed and the
            // same request can succeed (a new slug is picked): 409 + CONFLICT_001 / Retry-After (REQ-RUNTIME-003).
            if (WorkspaceImportUnit::isRetryable($e) || $e instanceof WorkspaceSlugRaceException) {
                $this->flash('error', 'import.error.busy');

                return $this->importPage($form, ...$this->conflictAnswer($request, $e));
            }
            // Audit ZKZ-I-4: the cause is kept for the operator (class and route only: never the document, its
            // title nor the message, which may quote values).
            $this->logger->warning('Api Studio: import without a workspace failed ({exception_class}).', [
                'exception_class' => $e::class,
                'route'           => 'nowo_api_studio_io_import_openapi_new',
            ]);
            $this->flash('error', 'import.error');

            return $this->importPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $id = (int) $workspace->getId();
        $this->dispatchEvent(new ApiWorkspaceCreatedCommittedEvent($id, $workspace->getSlug(), $tenant, $actorId, $workspace->getScope()?->value));
        $this->resourceChanged(ApiStudioResourceChangedEvent::TYPE_WORKSPACE, $id, $id, ApiStudioResourceChangedEvent::ACTION_IMPORTED);
        $this->flash('success', 'flash.imported', [
            '%services%'          => $result->servicesCreated,
            '%endpoints%'         => $result->endpointsCreated,
            '%variables_new%'     => $result->variablesCreated,
            '%variables_updated%' => $result->variablesUpdated,
            '%environments%'      => $result->environmentsCreated,
        ]);

        return $this->redirectToRoute('nowo_api_studio_workspace_show', ['id' => $id]);
    }

    /**
     * Status and headers of a conflict: the conflict subscriber's policy (409 or 503, `X-Conflict-Code: CONFLICT_001`
     * and `Retry-After` when nothing was committed, `CONFLICT_002` otherwise).
     *
     * @return array{int, array<string, string>}
     */
    private function conflictAnswer(Request $request, Throwable $failure): array
    {
        /** @var ConcurrencyConflictSubscriber $conflicts */
        $conflicts = $this->container->get(ConcurrencyConflictSubscriber::class);

        return $conflicts->answerFor($request, $failure);
    }

    /**
     * @param FormInterface<mixed> $form
     * @param array<string, string> $headers
     */
    private function importPage(FormInterface $form, int $status, array $headers = []): Response
    {
        return $this->renderPage('@NowoApiStudioBundle/import_export/import.html.twig', [
            'page' => $this->pages()->importNewWorkspace($form->createView()),
        ], new Response(status: $status, headers: $headers));
    }
}
