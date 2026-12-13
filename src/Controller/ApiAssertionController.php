<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Controller;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Assertion\AssertionDefinition;
use Nowo\ApiStudioBundle\Concurrency\StaleEditException;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Form\ApiAssertionFormType;
use Nowo\ApiStudioBundle\Form\RowVersionField;
use Nowo\ApiStudioBundle\Repository\ApiAssertionRepository;
use Nowo\ApiStudioBundle\Repository\ApiEndpointRepository;
use Nowo\ApiStudioBundle\Repository\ApiServiceRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\FolderAccess;
use Nowo\ApiStudioBundle\Ui\ApiStudioPages;
use OverflowException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Assertions of an endpoint (1.27.0, spec 004 US1; `runner.enabled`, 404 otherwise): the list (`workspace.view`),
 * create, edit and delete (`workspace.edit`, and the host folder checker's edit right on the endpoint's folder). A
 * create counts the endpoint's assertions under the endpoint row lock (`runner.max_assertions_per_endpoint`); an edit
 * is guarded by the row version.
 */
#[Route(path: '/workspaces/{workspaceId}/services/{serviceId}/endpoints/{endpointId}/assertions', name: 'nowo_api_studio_assertion_')]
final class ApiAssertionController extends AbstractController
{
    use ApiStudioPageTrait;
    use AuthorizesTrait;
    use CsrfOnlyFormValidationTrait;
    use RowVersionEditTrait;
    use SlugConflictTrait;

    private const IDS = ['workspaceId' => '\d+', 'serviceId' => '\d+', 'endpointId' => '\d+'];

    public function __construct(
        private readonly ApiWorkspaceRepository $workspaceRepository,
        private readonly ApiServiceRepository $serviceRepository,
        private readonly ApiEndpointRepository $endpointRepository,
        private readonly ApiAssertionRepository $assertionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?FolderAccess $folderAccess = null,
        private readonly bool $enabled = false,
        private readonly int $maxPerEndpoint = 20,
    ) {
    }

    #[Route('', name: 'index', requirements: self::IDS, methods: ['GET'])]
    public function index(int $workspaceId, int $serviceId, int $endpointId): Response
    {
        $context = $this->requireContext($workspaceId, $serviceId, $endpointId, ApiStudioAction::WorkspaceView);

        return $this->renderPage('@NowoApiStudioBundle/assertion/index.html.twig', [
            'page' => $this->pages()->assertionIndex($context['workspace'], $context['service'], $context['endpoint'], $this->assertionRepository->findByEndpoint($context['endpoint'])),
        ]);
    }

    #[Route('/new', name: 'new', requirements: self::IDS, methods: ['GET', 'POST'])]
    public function new(Request $request, int $workspaceId, int $serviceId, int $endpointId): Response
    {
        $context   = $this->requireContext($workspaceId, $serviceId, $endpointId, ApiStudioAction::WorkspaceEdit);
        $endpoint  = $context['endpoint'];
        $assertion = (new ApiAssertion())->setEndpoint($endpoint);
        $form      = $this->createForm(ApiAssertionFormType::class, $assertion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->definitionValid($form, $assertion)) {
            $this->entityManager->persist($assertion);
            try {
                // REQ-RUNTIME-003: the count and the insert under the endpoint row lock (two creates cannot pass the limit).
                $saved = $this->saveNew($form, function () use ($endpoint): void {
                    $this->entityManager->lock($endpoint, LockMode::PESSIMISTIC_WRITE);
                    if ($this->assertionRepository->countByEndpoint($endpoint) >= $this->maxPerEndpoint) {
                        throw new OverflowException('assertion.error.limit');
                    }
                });
            } catch (OverflowException $e) {
                $this->entityManager->detach($assertion);
                $form->addError(new FormError($this->translate($e->getMessage(), ['%max%' => $this->maxPerEndpoint])));
                $saved = false;
            }
            if ($saved) {
                $this->flash('success', 'flash.created');

                return $this->redirectToRoute('nowo_api_studio_assertion_index', ['workspaceId' => $workspaceId, 'serviceId' => $serviceId, 'endpointId' => $endpointId]);
            }
        }

        return $this->renderPage('@NowoApiStudioBundle/assertion/form.html.twig', [
            'page' => $this->pages()->assertionForm($context['workspace'], $context['service'], $endpoint, null, $form->createView()),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/edit', name: 'edit', requirements: self::IDS + ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $workspaceId, int $serviceId, int $endpointId, int $id): Response
    {
        $context   = $this->requireContext($workspaceId, $serviceId, $endpointId, ApiStudioAction::WorkspaceEdit);
        $assertion = $this->requireAssertion($id, $context['endpoint']);
        $form      = $this->createForm(ApiAssertionFormType::class, $assertion, [RowVersionField::OPTION => $assertion->getRowVersion()]);
        $form->handleRequest($request);
        $status  = $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
        $headers = [];

        if ($form->isSubmitted() && $form->isValid() && $this->definitionValid($form, $assertion)) {
            try {
                if ($this->saveEdit($form, $assertion)) {
                    $this->flash('success', 'flash.updated');

                    return $this->redirectToRoute('nowo_api_studio_assertion_index', ['workspaceId' => $workspaceId, 'serviceId' => $serviceId, 'endpointId' => $endpointId]);
                }
            } catch (StaleEditException) {
                // Saved by someone else after this form was rendered: the form again, with the stored data.
                [$status, $headers] = $this->answerStaleEdit($request, $assertion);
                $form               = $this->createForm(ApiAssertionFormType::class, $assertion, [RowVersionField::OPTION => $assertion->getRowVersion()]);
                $this->flash('error', StaleEditException::MESSAGE_KEY);
            }
        }

        return $this->renderPage('@NowoApiStudioBundle/assertion/form.html.twig', [
            'page' => $this->pages()->assertionForm(
                $context['workspace'],
                $context['service'],
                $context['endpoint'],
                $assertion,
                $form->createView(),
                $this->csrfOnlyForm(
                    $this->generateUrl('nowo_api_studio_assertion_delete', ['workspaceId' => $workspaceId, 'serviceId' => $serviceId, 'endpointId' => $endpointId, 'id' => $id]),
                    'delete_assertion' . $id,
                ),
            ),
        ], new Response(status: $status, headers: $headers));
    }

    #[Route('/{id}/delete', name: 'delete', requirements: self::IDS + ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $workspaceId, int $serviceId, int $endpointId, int $id): Response
    {
        $context   = $this->requireContext($workspaceId, $serviceId, $endpointId, ApiStudioAction::WorkspaceEdit);
        $assertion = $this->requireAssertion($id, $context['endpoint']);
        if (!$this->isCsrfOnlyFormValid($request, 'delete_assertion' . $id)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->entityManager->remove($assertion);
        $this->entityManager->flush();
        $this->flash('success', 'flash.deleted');

        return $this->redirectToRoute('nowo_api_studio_assertion_index', ['workspaceId' => $workspaceId, 'serviceId' => $serviceId, 'endpointId' => $endpointId]);
    }

    /**
     * The rules between the fields ({@see AssertionDefinition}); a broken one is a form error.
     *
     * @param FormInterface<ApiAssertion> $form
     */
    private function definitionValid(FormInterface $form, ApiAssertion $assertion): bool
    {
        $error = AssertionDefinition::error($assertion);
        if ($error === null) {
            return true;
        }
        $field = match ($error) {
            'assertion.error.operator'                                                                                        => 'operator',
            'assertion.error.target_required', 'assertion.error.header', 'assertion.error.json_path', 'assertion.error.xpath' => 'target',
            default                                                                                                           => 'expected',
        };
        $form->get($field)->addError(new FormError($this->translate($error)));

        return false;
    }

    /**
     * @return array{workspace: ApiWorkspace, service: ApiService, endpoint: ApiEndpoint}
     */
    private function requireContext(int $workspaceId, int $serviceId, int $endpointId, ApiStudioAction $action): array
    {
        if (!$this->enabled) {
            throw $this->createNotFoundException('The runner is not enabled.');
        }

        $workspace = $this->authorization()->requireWorkspace($this->workspaceRepository->find($workspaceId), $action);
        $service   = $this->serviceRepository->find($serviceId);
        if (!$service instanceof ApiService || $service->getWorkspace()?->getId() !== $workspace->getId()) {
            throw $this->createNotFoundException('Service not found.');
        }
        $endpoint = $this->endpointRepository->find($endpointId);
        if (!$endpoint instanceof ApiEndpoint || $endpoint->getService()?->getId() !== $service->getId()) {
            throw $this->createNotFoundException('Endpoint not found.');
        }
        // A host folder checker may hide (404) or lock (403) the endpoint's folder.
        $endpoint = $this->folderAccess instanceof FolderAccess ? $this->folderAccess->requireEndpoint($endpoint, $action) : $endpoint;

        return ['workspace' => $workspace, 'service' => $service, 'endpoint' => $endpoint];
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function translate(string $key, array $parameters = []): string
    {
        $translator = $this->container->has('translator') ? $this->container->get('translator') : null;

        return $translator instanceof TranslatorInterface ? $translator->trans($key, $parameters, ApiStudioPages::DOMAIN) : $key;
    }

    private function requireAssertion(int $id, ApiEndpoint $endpoint): ApiAssertion
    {
        $assertion = $this->assertionRepository->find($id);
        if (!$assertion instanceof ApiAssertion || $assertion->getEndpoint()?->getId() !== $endpoint->getId()) {
            throw $this->createNotFoundException('Assertion not found.');
        }

        return $assertion;
    }
}
