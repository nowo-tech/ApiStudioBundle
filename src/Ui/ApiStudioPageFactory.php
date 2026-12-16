<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Ui;

use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Scope\ScopeLabelProviderInterface;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Security\ApiStudioRouteActions;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\Crumb;
use Nowo\UiKitBundle\View\DashboardPage;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\KpiTile;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_keys;
use function array_values;
use function is_string;
use function strtoupper;

/**
 * Builds the UiKit view models (REQ-UI-003) of every Api Studio page: page headers with their actions and
 * breadcrumbs, list rows (plain arrays), detail sections, form pages with the delete zone behind the UiKit confirm
 * contract. Labels are {@see ApiStudioPages::label()} keys of the NowoApiStudioBundle domain; the scaffolds translate
 * them. Stateless (only the URL generator and the configuration): safe in worker mode.
 */
final readonly class ApiStudioPageFactory
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ApiStudioPages $pages = new ApiStudioPages(),
        private ?ApiStudioAuthorization $authorization = null,
        private bool $foldersEnabled = false,
        private ?ScopeLabelProviderInterface $scopeLabels = null,
        private bool $runnerEnabled = false,
    ) {
    }

    /**
     * Controller variables plus the shared page variables ({@see ApiStudioPages::context()}).
     *
     * @param array<string, mixed> $vars
     *
     * @return array<string, mixed>
     */
    public function context(array $vars): array
    {
        return $this->pages->context($vars);
    }

    /**
     * Dashboard. 1.29: without any workspace (`$workspaces === 0`) no KPI tiles — the page shows one empty state
     * ({@see dashboardEmptyActions()}).
     */
    public function dashboard(int $workspaces, int $services, int $endpoints): DashboardPage
    {
        return new DashboardPage(
            header: new PageHeader(
                ApiStudioPages::label('page.dashboard'),
                ApiStudioPages::label('dashboard.subtitle'),
                self::actions([$this->newWorkspaceAction($this->headerVariant())]),
                actionsLayout: $this->headerLayout(),
            ),
            kpis: $workspaces === 0 ? [] : [
                new KpiTile(ApiStudioPages::label('dashboard.stat.workspaces'), $workspaces, href: $this->url('nowo_api_studio_workspace_index')),
                new KpiTile(ApiStudioPages::label('dashboard.stat.services'), $services),
                new KpiTile(ApiStudioPages::label('dashboard.stat.endpoints'), $endpoints),
            ],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-dashboard'],
        );
    }

    /**
     * The create actions of the dashboard's empty state (1.29): New workspace and Import OpenAPI, each only when the
     * viewer may use it (the same routes and gates as the header's actions); empty when neither is granted.
     *
     * @return list<Action>
     */
    public function dashboardEmptyActions(): array
    {
        return self::actions([
            $this->newWorkspaceAction('primary', 'api-studio-empty-new-workspace'),
            $this->permitted('nowo_api_studio_io_import_openapi_new', null)
                ? new Action('import', ApiStudioPages::label('action.import_openapi'), $this->url('nowo_api_studio_io_import_openapi_new'), variant: 'secondary', attributes: ['data-testid' => 'api-studio-empty-import-openapi'])
                : null,
        ]);
    }

    /**
     * Import of an OpenAPI document into a new workspace (1.29): API Studio > Workspaces > title; cancel = the dashboard.
     */
    public function importNewWorkspace(FormView $form): FormPage
    {
        $back  = $this->url('nowo_api_studio_dashboard');
        $title = ApiStudioPages::label('import.openapi.new_title');

        return new FormPage(
            header: new PageHeader(
                $title,
                ApiStudioPages::label('import.openapi.new_help'),
                breadcrumbs: [$this->homeCrumb(), new Crumb(ApiStudioPages::label('page.workspaces'), $this->url('nowo_api_studio_workspace_index')), new Crumb($title)],
                back: new BackLink($back, ApiStudioPages::label('action.back'), 'api-studio-back'),
            ),
            form: $form,
            submitLabel: ApiStudioPages::label('import.submit'),
            cancelHref: $back,
            cancelLabel: ApiStudioPages::label('action.cancel'),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-import-new-workspace'],
            formAttributes: ['enctype' => 'multipart/form-data'],
        );
    }

    /**
     * @param iterable<ApiWorkspace> $workspaces
     */
    public function workspaceIndex(iterable $workspaces, Pagination $pagination): ListPage
    {
        $workspaces = array_values([...$workspaces]);
        $badges     = $this->scopeBadges($workspaces);
        $rows       = [];
        foreach ($workspaces as $workspace) {
            $rows[] = [
                'id'    => $workspace->getId(),
                'name'  => $workspace->getName(),
                'slug'  => $workspace->getSlug(),
                'scope' => $badges[$workspace->getScopeKey()] ?? null,
                'href'  => $this->url('nowo_api_studio_workspace_show', ['id' => $workspace->getId()]),
                'edit'  => $this->permitted('nowo_api_studio_workspace_edit', $workspace) ? $this->url('nowo_api_studio_workspace_edit', ['id' => $workspace->getId()]) : null,
            ];
        }

        return new ListPage(
            header: new PageHeader(ApiStudioPages::label('page.workspaces'), null, self::actions([$this->newWorkspaceAction($this->headerVariant())]), [$this->homeCrumb(), new Crumb(ApiStudioPages::label('page.workspaces'))], actionsLayout: $this->headerLayout()),
            columns: [
                new Column('name', ApiStudioPages::label('field.name'), required: true),
                new Column('slug', ApiStudioPages::label('field.slug'), priority: 2),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => self::actions([
                Action::view((string) $row['href'], ApiStudioPages::label('action.open')),
                $row['edit'] !== null ? Action::edit((string) $row['edit'], ApiStudioPages::label('action.edit')) : null,
            ]),
            pagination: $pagination,
            empty: new EmptyState(null, ApiStudioPages::label('empty.workspaces'), $this->newWorkspaceAction()),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-workspaces'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    public function workspaceShow(ApiWorkspace $workspace): ShowPage
    {
        $id = $workspace->getId();

        return new ShowPage(
            header: new PageHeader(
                $workspace->getName(),
                $workspace->getDescription(),
                self::actions([
                    $this->permitted('nowo_api_studio_service_new', $workspace) ? new Action('create', ApiStudioPages::label('action.new_service'), $this->url('nowo_api_studio_service_new', ['workspaceId' => $id]), variant: $this->headerVariant(), attributes: ['data-testid' => 'api-studio-new-service']) : null,
                    $this->permitted('nowo_api_studio_environment_new', $workspace) ? new Action('create', ApiStudioPages::label('action.new_environment'), $this->url('nowo_api_studio_environment_new', ['workspaceId' => $id]), variant: $this->headerVariant() === 'primary' ? null : 'secondary') : null,
                    $this->permitted('nowo_api_studio_environment_index', $workspace) ? new Action('custom', ApiStudioPages::label('section.environments'), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $id])) : null,
                    $this->permitted('nowo_api_studio_io_hub', $workspace) ? new Action('import', ApiStudioPages::label('import_export.hub_title'), $this->url('nowo_api_studio_io_hub', ['workspaceId' => $id])) : null,
                    $this->runsAction($workspace),
                    $this->permitted('nowo_api_studio_workspace_edit', $workspace) ? Action::edit($this->url('nowo_api_studio_workspace_edit', ['id' => $id]), ApiStudioPages::label('action.edit')) : null,
                ]),
                $this->workspaceCrumbs($workspace, false),
                actionsLayout: $this->headerLayout(),
            ),
            sections: [
                new DetailSection(ApiStudioPages::label('section.details'), [
                    new DetailItem(ApiStudioPages::label('field.slug'), $workspace->getSlug()),
                    new DetailItem(ApiStudioPages::label('section.services'), $workspace->getServices()->count()),
                    new DetailItem(ApiStudioPages::label('section.environments'), $workspace->getEnvironments()->count(), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $id])),
                ], 'api-studio-workspace-details'),
            ],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-workspace'],
        );
    }

    /**
     * Create / edit form; the delete zone posts the CSRF-only form behind the UiKit confirm dialog.
     */
    public function workspaceForm(?ApiWorkspace $workspace, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $back = $workspace instanceof ApiWorkspace
            ? $this->url('nowo_api_studio_workspace_show', ['id' => $workspace->getId()])
            : $this->url('nowo_api_studio_workspace_index');
        $title  = ApiStudioPages::label($workspace instanceof ApiWorkspace ? 'page.edit_workspace' : 'page.new_workspace');
        $crumbs = $workspace instanceof ApiWorkspace ? [...$this->workspaceCrumbs($workspace), new Crumb($title)] : [$this->homeCrumb(), new Crumb(ApiStudioPages::label('page.workspaces'), $this->url('nowo_api_studio_workspace_index')), new Crumb($title)];

        return $this->formPage(
            $title,
            $workspace?->getName(),
            $crumbs,
            $back,
            $form,
            $workspace instanceof ApiWorkspace && $deleteForm instanceof FormView
                ? new Action(
                    'delete',
                    ApiStudioPages::label('action.delete'),
                    $this->url('nowo_api_studio_workspace_delete', ['id' => $workspace->getId()]),
                    method: 'POST',
                    confirm: new Confirm(
                        ApiStudioPages::label('workspace.delete_title'),
                        ApiStudioPages::label('workspace.delete_warning', ['%name%' => $workspace->getName()]),
                        ApiStudioPages::label('action.delete'),
                        cancelLabel: ApiStudioPages::label('action.cancel'),
                        expectedValue: $workspace->getName(),
                        expectedLabel: ApiStudioPages::label('service.delete_confirm_label', ['%name%' => $workspace->getName()]),
                    ),
                    attributes: ['data-testid' => 'api-studio-workspace-delete'],
                    form: $deleteForm,
                )
                : null,
            'api-studio-workspace-form',
        );
    }

    /**
     * @param iterable<ApiService> $services
     */
    public function serviceIndex(ApiWorkspace $workspace, iterable $services): ListPage
    {
        $wid  = $workspace->getId();
        $rows = [];
        foreach ($services as $service) {
            $params = ['workspaceId' => $wid, 'id' => $service->getId()];
            $rows[] = [
                'id'        => $service->getId(),
                'name'      => $service->getName(),
                'protocol'  => strtoupper($service->getProtocol()->value),
                'base_url'  => $service->getBaseUrl(),
                'endpoints' => $service->getEndpoints()->count(),
                'href'      => $this->url('nowo_api_studio_service_show', $params),
                'edit'      => $this->permitted('nowo_api_studio_service_edit', $workspace) ? $this->url('nowo_api_studio_service_edit', $params) : null,
                'list'      => $this->url('nowo_api_studio_endpoint_index', ['workspaceId' => $wid, 'serviceId' => $service->getId()]),
            ];
        }

        return new ListPage(
            header: new PageHeader(
                ApiStudioPages::label('section.services'),
                ApiStudioPages::label('service.collections_hint'),
                self::actions([$this->newServiceAction($workspace, $this->headerVariant())]),
                [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.services'))],
                actionsLayout: $this->headerLayout(),
            ),
            columns: [
                new Column('name', ApiStudioPages::label('field.name'), required: true),
                new Column('protocol', ApiStudioPages::label('field.protocol')),
                new Column('base_url', ApiStudioPages::label('field.base_url'), priority: 2),
                new Column('endpoints', ApiStudioPages::label('section.endpoints'), align: 'end', priority: 2),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => self::actions([
                Action::view((string) $row['href'], ApiStudioPages::label('action.open_service')),
                new Action('view', ApiStudioPages::label('action.view_endpoints'), (string) $row['list']),
                $row['edit'] !== null ? Action::edit((string) $row['edit'], ApiStudioPages::label('action.edit')) : null,
            ]),
            empty: new EmptyState(null, ApiStudioPages::label('empty.services'), $this->newServiceAction($workspace)),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-services'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    public function serviceShow(ApiWorkspace $workspace, ApiService $service): ShowPage
    {
        $wid = $workspace->getId();

        return new ShowPage(
            header: new PageHeader(
                $service->getName(),
                $service->getDescription(),
                self::actions([
                    $this->permitted('nowo_api_studio_endpoint_new', $workspace) ? new Action('create', ApiStudioPages::label('action.new_endpoint'), $this->url('nowo_api_studio_endpoint_new', ['workspaceId' => $wid, 'serviceId' => $service->getId()]), variant: $this->headerVariant(), attributes: ['data-testid' => 'api-studio-new-endpoint']) : null,
                    $this->foldersEnabled && $this->permitted('nowo_api_studio_folder_new', $workspace) ? new Action('create', ApiStudioPages::label('action.new_folder'), $this->url('nowo_api_studio_folder_new', ['workspaceId' => $wid, 'serviceId' => $service->getId()]), variant: $this->headerVariant() === 'primary' ? null : 'secondary', attributes: ['data-testid' => 'api-studio-new-folder']) : null,
                    $this->permitted('nowo_api_studio_environment_index', $workspace) ? new Action('custom', ApiStudioPages::label('section.environments'), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $wid])) : null,
                    $this->runnerEnabled && $this->permitted('nowo_api_studio_run_start', $workspace) ? new Action('run', ApiStudioPages::label('action.run_collection'), $this->url('nowo_api_studio_run_start', ['workspaceId' => $wid, 'serviceId' => $service->getId()]), attributes: ['data-testid' => 'api-studio-run-collection']) : null,
                    $this->runsAction($workspace),
                    $this->permitted('nowo_api_studio_service_edit', $workspace) ? Action::edit($this->url('nowo_api_studio_service_edit', ['workspaceId' => $wid, 'id' => $service->getId()]), ApiStudioPages::label('action.edit')) : null,
                ]),
                [...$this->workspaceCrumbs($workspace), new Crumb($service->getName())],
                actionsLayout: $this->headerLayout(),
            ),
            sections: [
                new DetailSection(ApiStudioPages::label('section.details'), [
                    new DetailItem(ApiStudioPages::label('field.protocol'), strtoupper($service->getProtocol()->value)),
                    new DetailItem(ApiStudioPages::label('field.base_url'), $service->getBaseUrl()),
                    new DetailItem(ApiStudioPages::label('field.auth_type'), $service->getAuthType()->value),
                    new DetailItem(ApiStudioPages::label('section.endpoints'), $service->getEndpoints()->count(), $this->url('nowo_api_studio_endpoint_index', ['workspaceId' => $wid, 'serviceId' => $service->getId()])),
                ], 'api-studio-service-details'),
            ],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-service'],
        );
    }

    /**
     * The delete form carries the service name (`confirmation`): the UiKit confirm dialog asks the user to type it.
     */
    public function serviceForm(ApiWorkspace $workspace, ?ApiService $service, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $wid  = $workspace->getId();
        $back = $service instanceof ApiService
            ? $this->url('nowo_api_studio_service_show', ['workspaceId' => $wid, 'id' => $service->getId()])
            : $this->url('nowo_api_studio_workspace_show', ['id' => $wid]);
        $title  = ApiStudioPages::label($service instanceof ApiService ? 'page.edit_service' : 'page.new_service');
        $crumbs = [...$this->workspaceCrumbs($workspace)];
        if ($service instanceof ApiService) {
            $crumbs[] = new Crumb($service->getName(), $back);
        }
        $crumbs[] = new Crumb($title);

        $delete = null;
        if ($service instanceof ApiService && $deleteForm instanceof FormView) {
            $delete = new Action(
                'delete',
                ApiStudioPages::label('action.delete'),
                $this->url('nowo_api_studio_service_delete', ['workspaceId' => $wid, 'id' => $service->getId()]),
                method: 'POST',
                confirm: new Confirm(
                    ApiStudioPages::label('service.delete_title'),
                    ApiStudioPages::label('service.delete_warning', ['%name%' => $service->getName()]),
                    ApiStudioPages::label('action.delete'),
                    cancelLabel: ApiStudioPages::label('action.cancel'),
                    expectedValue: $service->getName(),
                    expectedLabel: ApiStudioPages::label('service.delete_confirm_label', ['%name%' => $service->getName()]),
                ),
                attributes: ['data-testid' => 'api-studio-service-delete'],
                form: $deleteForm,
            );
        }

        return $this->formPage($title, $workspace->getName(), $crumbs, $back, $form, $delete, 'api-studio-service-form');
    }

    /**
     * @param iterable<ApiEndpoint> $endpoints
     */
    public function endpointIndex(ApiWorkspace $workspace, ApiService $service, iterable $endpoints): ListPage
    {
        $base = ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId()];
        $rows = [];
        foreach ($endpoints as $endpoint) {
            $rows[] = [
                'id'       => $endpoint->getId(),
                'method'   => $endpoint->getMethod()->value,
                'name'     => $endpoint->getName(),
                'path'     => $endpoint->getPath(),
                'examples' => $endpoint->getRequestExamples()->count(),
                'href'     => $this->url('nowo_api_studio_endpoint_show', $base + ['id' => $endpoint->getId()]),
                'edit'     => $this->permitted('nowo_api_studio_endpoint_edit', $workspace) ? $this->url('nowo_api_studio_endpoint_edit', $base + ['id' => $endpoint->getId()]) : null,
            ];
        }

        return new ListPage(
            header: new PageHeader(
                ApiStudioPages::label('section.endpoints'),
                $service->getBaseUrl(),
                self::actions([$this->permitted('nowo_api_studio_endpoint_new', $workspace) ? new Action('create', ApiStudioPages::label('action.new_endpoint'), $this->url('nowo_api_studio_endpoint_new', $base), variant: $this->headerVariant()) : null]),
                [...$this->serviceCrumbs($workspace, $service), new Crumb(ApiStudioPages::label('section.endpoints'))],
                actionsLayout: $this->headerLayout(),
            ),
            columns: [
                new Column('method', ApiStudioPages::label('field.method')),
                new Column('name', ApiStudioPages::label('field.name'), required: true),
                new Column('path', ApiStudioPages::label('field.path'), priority: 2),
                new Column('examples', ApiStudioPages::label('examples.use_cases'), align: 'end', priority: 3),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => self::actions([
                Action::view((string) $row['href'], ApiStudioPages::label('action.open')),
                $row['edit'] !== null ? Action::edit((string) $row['edit'], ApiStudioPages::label('action.edit')) : null,
            ]),
            empty: new EmptyState(null, ApiStudioPages::label('empty.endpoints')),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-endpoints'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    /**
     * The request console: header only (the console is the bundle-specific content of the show scaffold).
     */
    public function endpointShow(ApiWorkspace $workspace, ApiService $service, ApiEndpoint $endpoint): ShowPage
    {
        $wid = $workspace->getId();

        return new ShowPage(
            header: new PageHeader(
                $endpoint->getName(),
                $endpoint->getMethod()->value . ' ' . $endpoint->getPath(),
                self::actions([
                    $this->permitted('nowo_api_studio_environment_index', $workspace) ? new Action('custom', ApiStudioPages::label('section.environments'), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $wid])) : null,
                    $this->runnerEnabled && $this->permitted('nowo_api_studio_assertion_index', $workspace) ? new Action('custom', ApiStudioPages::label('section.assertions'), $this->url('nowo_api_studio_assertion_index', ['workspaceId' => $wid, 'serviceId' => $service->getId(), 'endpointId' => $endpoint->getId()]), attributes: ['data-testid' => 'api-studio-assertions']) : null,
                    $this->permitted('nowo_api_studio_endpoint_edit', $workspace) ? Action::edit($this->url('nowo_api_studio_endpoint_edit', ['workspaceId' => $wid, 'serviceId' => $service->getId(), 'id' => $endpoint->getId()]), ApiStudioPages::label('action.edit')) : null,
                ]),
                [...$this->serviceCrumbs($workspace, $service), ...$this->folderCrumbs($endpoint->getFolder()), new Crumb($endpoint->getName())],
                actionsLayout: $this->headerLayout(),
            ),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-endpoint'],
        );
    }

    public function endpointForm(ApiWorkspace $workspace, ApiService $service, ?ApiEndpoint $endpoint, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $base  = ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId()];
        $title = ApiStudioPages::label($endpoint instanceof ApiEndpoint ? 'page.edit_endpoint' : 'page.new_endpoint');
        $back  = $endpoint instanceof ApiEndpoint
            ? $this->url('nowo_api_studio_endpoint_show', $base + ['id' => $endpoint->getId()])
            : $this->url('nowo_api_studio_service_show', ['workspaceId' => $workspace->getId(), 'id' => $service->getId()]);
        $crumbs = $this->serviceCrumbs($workspace, $service);
        if ($endpoint instanceof ApiEndpoint) {
            $crumbs[] = new Crumb($endpoint->getName(), $back);
        }
        $crumbs[] = new Crumb($title);

        return $this->formPage(
            $title,
            $service->getName(),
            $crumbs,
            $back,
            $form,
            $endpoint instanceof ApiEndpoint && $deleteForm instanceof FormView
                ? $this->deleteAction($this->url('nowo_api_studio_endpoint_delete', $base + ['id' => $endpoint->getId()]), $deleteForm, 'api-studio-endpoint-delete')
                : null,
            'api-studio-endpoint-form',
        );
    }

    /**
     * Folder form (1.14): new (under $parent when given) or edit, with the delete zone (children move up).
     */
    public function folderForm(ApiWorkspace $workspace, ApiService $service, ?ApiFolder $folder, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $base   = ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId()];
        $title  = ApiStudioPages::label($folder instanceof ApiFolder ? 'page.edit_folder' : 'page.new_folder');
        $back   = $this->url('nowo_api_studio_service_show', ['workspaceId' => $workspace->getId(), 'id' => $service->getId()]);
        $crumbs = [...$this->serviceCrumbs($workspace, $service), ...$this->folderCrumbs($folder), new Crumb($title)];

        $delete = null;
        if ($folder instanceof ApiFolder && $deleteForm instanceof FormView) {
            $delete = new Action(
                'delete',
                ApiStudioPages::label('action.delete'),
                $this->url('nowo_api_studio_folder_delete', $base + ['id' => $folder->getId()]),
                method: 'POST',
                confirm: new Confirm(
                    ApiStudioPages::label('folder.delete_title'),
                    ApiStudioPages::label('folder.delete_warning', ['%name%' => $folder->getName()]),
                    ApiStudioPages::label('action.delete'),
                    cancelLabel: ApiStudioPages::label('action.cancel'),
                ),
                attributes: ['data-testid' => 'api-studio-folder-delete'],
                form: $deleteForm,
            );
        }

        return $this->formPage($title, $service->getName(), $crumbs, $back, $form, $delete, 'api-studio-folder-form');
    }

    /**
     * @param iterable<ApiEnvironment> $environments
     */
    public function environmentIndex(ApiWorkspace $workspace, iterable $environments): ListPage
    {
        $wid  = $workspace->getId();
        $rows = [];
        foreach ($environments as $environment) {
            $params = ['workspaceId' => $wid, 'id' => $environment->getId()];
            $rows[] = [
                'id'        => $environment->getId(),
                'name'      => $environment->getName(),
                'default'   => $environment->isDefault(),
                'variables' => $environment->getVariables()->count(),
                'href'      => $this->url('nowo_api_studio_environment_show', $params),
                'edit'      => $this->permitted('nowo_api_studio_environment_edit', $workspace) ? $this->url('nowo_api_studio_environment_edit', $params) : null,
            ];
        }

        return new ListPage(
            header: new PageHeader(
                ApiStudioPages::label('section.environments'),
                ApiStudioPages::label('variables.key_syntax_hint'),
                self::actions([$this->newEnvironmentAction($workspace, $this->headerVariant())]),
                [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.environments'))],
                actionsLayout: $this->headerLayout(),
            ),
            columns: [
                new Column('name', ApiStudioPages::label('field.name'), required: true),
                new Column('variables', ApiStudioPages::label('field.variables'), align: 'end'),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => self::actions([
                Action::view((string) $row['href'], ApiStudioPages::label('action.open')),
                $row['edit'] !== null ? Action::edit((string) $row['edit'], ApiStudioPages::label('action.edit')) : null,
            ]),
            empty: new EmptyState(null, ApiStudioPages::label('empty.environments'), $this->newEnvironmentAction($workspace)),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-environments'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    public function environmentShow(ApiWorkspace $workspace, ApiEnvironment $environment): ShowPage
    {
        $wid    = $workspace->getId();
        $params = ['workspaceId' => $wid, 'environmentId' => $environment->getId()];
        $export = [];
        foreach (['json' => 'JSON', 'yaml' => 'YAML', 'env' => '.env'] as $format => $label) {
            if ($this->permitted('nowo_api_studio_io_export_variables_environment', $workspace)) {
                $export[] = new DetailItem($label, $format, $this->url('nowo_api_studio_io_export_variables_environment', $params + ['format' => $format]));
            }
        }

        return new ShowPage(
            header: new PageHeader(
                $environment->getName(),
                $environment->getSlug(),
                self::actions([
                    $this->permitted('nowo_api_studio_io_import_variables_environment', $workspace) ? new Action('import', ApiStudioPages::label('import.variables.environment_short'), $this->url('nowo_api_studio_io_import_variables_environment', $params)) : null,
                    $this->permitted('nowo_api_studio_environment_edit', $workspace) ? Action::edit($this->url('nowo_api_studio_environment_edit', ['workspaceId' => $wid, 'id' => $environment->getId()]), ApiStudioPages::label('action.edit')) : null,
                ]),
                [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.environments'), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $wid])), new Crumb($environment->getName())],
                actionsLayout: $this->headerLayout(),
            ),
            sections: [new DetailSection(ApiStudioPages::label('import_export.export_title'), $export, 'api-studio-environment-export')],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-environment'],
        );
    }

    public function environmentForm(ApiWorkspace $workspace, ?ApiEnvironment $environment, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $wid   = $workspace->getId();
        $title = ApiStudioPages::label($environment instanceof ApiEnvironment ? 'page.edit_environment' : 'page.new_environment');
        $back  = $environment instanceof ApiEnvironment
            ? $this->url('nowo_api_studio_environment_show', ['workspaceId' => $wid, 'id' => $environment->getId()])
            : $this->url('nowo_api_studio_environment_index', ['workspaceId' => $wid]);
        $crumbs = [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.environments'), $this->url('nowo_api_studio_environment_index', ['workspaceId' => $wid]))];
        if ($environment instanceof ApiEnvironment) {
            $crumbs[] = new Crumb($environment->getName(), $back);
        }
        $crumbs[] = new Crumb($title);

        return $this->formPage(
            $title,
            $workspace->getName(),
            $crumbs,
            $back,
            $form,
            $environment instanceof ApiEnvironment && $deleteForm instanceof FormView
                ? $this->deleteAction($this->url('nowo_api_studio_environment_delete', ['workspaceId' => $wid, 'id' => $environment->getId()]), $deleteForm, 'api-studio-environment-delete')
                : null,
            'api-studio-environment-form',
        );
    }

    /**
     * Import / export hub: two detail sections of links.
     */
    public function importExportHub(ApiWorkspace $workspace): ShowPage
    {
        $wid = $workspace->getId();
        $ws  = ['workspaceId' => $wid];

        return new ShowPage(
            header: new PageHeader(
                ApiStudioPages::label('import_export.hub_title'),
                ApiStudioPages::label('import_export.hub_subtitle'),
                breadcrumbs: [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('import_export.hub_title'))],
                back: new BackLink($this->url('nowo_api_studio_workspace_show', ['id' => $wid]), $workspace->getName(), 'api-studio-back'),
            ),
            sections: [
                new DetailSection(ApiStudioPages::label('import_export.import_title'), self::items([
                    $this->permitted('nowo_api_studio_io_import_openapi', $workspace) ? new DetailItem(ApiStudioPages::label('import.openapi.title'), ApiStudioPages::label('import.format.openapi'), $this->url('nowo_api_studio_io_import_openapi', $ws)) : null,
                    $this->permitted('nowo_api_studio_io_import_postman', $workspace) ? new DetailItem(ApiStudioPages::label('import.postman.title'), ApiStudioPages::label('import.format.postman'), $this->url('nowo_api_studio_io_import_postman', $ws)) : null,
                    $this->permitted('nowo_api_studio_io_import_variables_workspace', $workspace) ? new DetailItem(ApiStudioPages::label('import.variables.workspace_title'), 'JSON · YAML · .env', $this->url('nowo_api_studio_io_import_variables_workspace', $ws)) : null,
                ]), 'api-studio-io-import'),
                new DetailSection(ApiStudioPages::label('import_export.export_title'), self::items([
                    $this->permitted('nowo_api_studio_io_export_openapi_workspace', $workspace) ? new DetailItem(ApiStudioPages::label('export.openapi.workspace'), 'OpenAPI', $this->url('nowo_api_studio_io_export_openapi_workspace', $ws)) : null,
                    $this->permitted('nowo_api_studio_io_export_variables_workspace', $workspace) ? new DetailItem(ApiStudioPages::label('export.variables.workspace_json'), 'JSON', $this->url('nowo_api_studio_io_export_variables_workspace', $ws + ['format' => 'json'])) : null,
                    $this->permitted('nowo_api_studio_io_export_variables_workspace', $workspace) ? new DetailItem(ApiStudioPages::label('export.variables.workspace_yaml'), 'YAML', $this->url('nowo_api_studio_io_export_variables_workspace', $ws + ['format' => 'yaml'])) : null,
                    $this->permitted('nowo_api_studio_io_export_variables_workspace', $workspace) ? new DetailItem(ApiStudioPages::label('export.variables.workspace_env'), '.env', $this->url('nowo_api_studio_io_export_variables_workspace', $ws + ['format' => 'env'])) : null,
                ]), 'api-studio-io-export'),
            ],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-io-hub'],
        );
    }

    /**
     * Import form (OpenAPI, Postman or variables) of a workspace, a service or an environment.
     */
    public function import(ApiWorkspace $workspace, string $titleKey, FormView $form, ?ApiService $service = null, ?ApiEnvironment $environment = null): FormPage
    {
        $wid    = $workspace->getId();
        $crumbs = $this->workspaceCrumbs($workspace);
        if ($service instanceof ApiService) {
            $back     = $this->url('nowo_api_studio_service_show', ['workspaceId' => $wid, 'id' => $service->getId()]);
            $crumbs[] = new Crumb($service->getName(), $back);
        } elseif ($environment instanceof ApiEnvironment) {
            $back     = $this->url('nowo_api_studio_environment_show', ['workspaceId' => $wid, 'id' => $environment->getId()]);
            $crumbs[] = new Crumb($environment->getName(), $back);
        } else {
            $back     = $this->url('nowo_api_studio_io_hub', ['workspaceId' => $wid]);
            $crumbs[] = new Crumb(ApiStudioPages::label('import_export.hub_title'), $back);
        }
        $title    = ApiStudioPages::label($titleKey);
        $crumbs[] = new Crumb($title);

        return new FormPage(
            header: new PageHeader($title, ApiStudioPages::label('import.help'), breadcrumbs: $crumbs, back: new BackLink($back, ApiStudioPages::label('action.back'), 'api-studio-back')),
            form: $form,
            submitLabel: ApiStudioPages::label('import.submit'),
            cancelHref: $back,
            cancelLabel: ApiStudioPages::label('action.cancel'),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-import'],
            formAttributes: ['enctype' => 'multipart/form-data'],
        );
    }

    /**
     * Assertions of an endpoint (1.27.0, spec 004 US1): the test cases the run report and the console evaluate.
     *
     * @param iterable<ApiAssertion> $assertions
     */
    public function assertionIndex(ApiWorkspace $workspace, ApiService $service, ApiEndpoint $endpoint, iterable $assertions): ListPage
    {
        $base    = ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId(), 'endpointId' => $endpoint->getId()];
        $canEdit = $this->permitted('nowo_api_studio_assertion_edit', $workspace);
        $rows    = [];
        foreach ($assertions as $assertion) {
            $rows[] = [
                'id'       => $assertion->getId(),
                'type'     => $assertion->getType()->value,
                'target'   => $assertion->getTarget(),
                'operator' => $assertion->getOperator()->value,
                'expected' => $assertion->getType() === AssertionType::JsonSchema ? null : $assertion->getExpected(),
                'enabled'  => $assertion->isEnabled(),
                'edit'     => $canEdit ? $this->url('nowo_api_studio_assertion_edit', $base + ['id' => $assertion->getId()]) : null,
            ];
        }
        $endpointHref = $this->url('nowo_api_studio_endpoint_show', ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId(), 'id' => $endpoint->getId()]);

        return new ListPage(
            header: new PageHeader(
                ApiStudioPages::label('section.assertions'),
                $endpoint->getMethod()->value . ' ' . $endpoint->getPath(),
                self::actions([$this->newAssertionAction($workspace, $base, $this->headerVariant())]),
                [...$this->serviceCrumbs($workspace, $service), new Crumb($endpoint->getName(), $endpointHref), new Crumb(ApiStudioPages::label('section.assertions'))],
                actionsLayout: $this->headerLayout(),
                back: new BackLink($endpointHref, ApiStudioPages::label('action.back'), 'api-studio-back'),
            ),
            columns: [
                new Column('type', ApiStudioPages::label('api_assertion_form.type.label'), required: true),
                new Column('target', ApiStudioPages::label('api_assertion_form.target.label'), priority: 2),
                new Column('operator', ApiStudioPages::label('api_assertion_form.operator.label')),
                new Column('expected', ApiStudioPages::label('api_assertion_form.expected.label'), priority: 2),
                new Column('enabled', ApiStudioPages::label('api_assertion_form.enabled.label'), priority: 3),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => self::actions([
                $row['edit'] !== null ? Action::edit((string) $row['edit'], ApiStudioPages::label('action.edit')) : null,
            ]),
            empty: new EmptyState(null, ApiStudioPages::label('empty.assertions'), $this->newAssertionAction($workspace, $base)),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-assertions-list'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    public function assertionForm(ApiWorkspace $workspace, ApiService $service, ApiEndpoint $endpoint, ?ApiAssertion $assertion, FormView $form, ?FormView $deleteForm = null): FormPage
    {
        $base   = ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId(), 'endpointId' => $endpoint->getId()];
        $title  = ApiStudioPages::label($assertion instanceof ApiAssertion ? 'page.edit_assertion' : 'page.new_assertion');
        $back   = $this->url('nowo_api_studio_assertion_index', $base);
        $crumbs = [
            ...$this->serviceCrumbs($workspace, $service),
            new Crumb($endpoint->getName(), $this->url('nowo_api_studio_endpoint_show', ['workspaceId' => $workspace->getId(), 'serviceId' => $service->getId(), 'id' => $endpoint->getId()])),
            new Crumb(ApiStudioPages::label('section.assertions'), $back),
            new Crumb($title),
        ];

        return $this->formPage(
            $title,
            $endpoint->getName(),
            $crumbs,
            $back,
            $form,
            $assertion instanceof ApiAssertion && $deleteForm instanceof FormView
                ? $this->deleteAction($this->url('nowo_api_studio_assertion_delete', $base + ['id' => $assertion->getId()]), $deleteForm, 'api-studio-assertion-delete')
                : null,
            'api-studio-assertion-form',
        );
    }

    /**
     * The run form of a service (1.27.0, spec 004 US2): folder, environment, iterations, stop at the first failure.
     */
    public function runForm(ApiWorkspace $workspace, ApiService $service, FormView $form): FormPage
    {
        $back   = $this->url('nowo_api_studio_service_show', ['workspaceId' => $workspace->getId(), 'id' => $service->getId()]);
        $title  = ApiStudioPages::label('page.run_collection');
        $crumbs = [...$this->serviceCrumbs($workspace, $service), new Crumb($title)];

        return new FormPage(
            header: new PageHeader($title, ApiStudioPages::label('run.help'), breadcrumbs: $crumbs, back: new BackLink($back, ApiStudioPages::label('action.back'), 'api-studio-back')),
            form: $form,
            submitLabel: ApiStudioPages::label('action.run_collection'),
            cancelHref: $back,
            cancelLabel: ApiStudioPages::label('action.cancel'),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-run-form'],
        );
    }

    /**
     * @param iterable<ApiRun> $runs
     */
    public function runIndex(ApiWorkspace $workspace, iterable $runs, Pagination $pagination): ListPage
    {
        $rows = [];
        foreach ($runs as $run) {
            $rows[] = [
                'id'         => $run->getId(),
                'target'     => $run->getTargetName(),
                'status'     => $run->getStatus()->value,
                'badge'      => self::statusBadge($run->getStatus()),
                'requests'   => $run->getRequestCount(),
                'failed'     => $run->getFailedCount(),
                'started_at' => $run->getStartedAt(),
                'href'       => $this->url('nowo_api_studio_run_show', ['workspaceId' => $workspace->getId(), 'id' => $run->getId()]),
            ];
        }

        return new ListPage(
            header: new PageHeader(ApiStudioPages::label('section.runs'), null, [], [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.runs'))], actionsLayout: $this->headerLayout()),
            columns: [
                new Column('target', ApiStudioPages::label('run.field.target'), required: true),
                new Column('status', ApiStudioPages::label('run.field.status')),
                new Column('requests', ApiStudioPages::label('run.field.requests'), align: 'end', priority: 2),
                new Column('failed', ApiStudioPages::label('run.field.failed'), align: 'end', priority: 2),
                new Column('started_at', ApiStudioPages::label('run.field.started_at'), priority: 3),
            ],
            rows: $rows,
            rowActions: static fn (array $row): array => [Action::view((string) $row['href'], ApiStudioPages::label('action.open'))],
            pagination: $pagination,
            empty: new EmptyState(null, ApiStudioPages::label('empty.runs')),
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-runs'],
            actionsLabel: ApiStudioPages::label('field.actions'),
        );
    }

    /**
     * A run report: the counts, then (template) one row per request with its assertion results.
     */
    public function runShow(ApiWorkspace $workspace, ApiRun $run): ShowPage
    {
        $wid    = $workspace->getId();
        $params = ['workspaceId' => $wid, 'id' => $run->getId()];
        $runs   = $this->url('nowo_api_studio_run_index', ['workspaceId' => $wid]);
        $title  = ApiStudioPages::label('page.run', ['%id%' => (string) $run->getId()]);

        return new ShowPage(
            header: new PageHeader(
                $title,
                $run->getTargetName(),
                [
                    new Action('download', ApiStudioPages::label('run.download_json'), $this->url('nowo_api_studio_run_report', $params + ['format' => 'json']), attributes: ['data-testid' => 'api-studio-run-json']),
                    new Action('download', ApiStudioPages::label('run.download_junit'), $this->url('nowo_api_studio_run_report', $params + ['format' => 'xml']), attributes: ['data-testid' => 'api-studio-run-junit']),
                ],
                [...$this->workspaceCrumbs($workspace), new Crumb(ApiStudioPages::label('section.runs'), $runs), new Crumb($title)],
                actionsLayout: $this->headerLayout(),
                back: new BackLink($runs, ApiStudioPages::label('action.back'), 'api-studio-back'),
            ),
            sections: [
                new DetailSection(ApiStudioPages::label('section.details'), self::items([
                    new DetailItem(ApiStudioPages::label('run.field.status'), ApiStudioPages::label('run.status.' . $run->getStatus()->value), badge: self::statusBadge($run->getStatus()), attributes: ['data-testid' => 'api-studio-run-status']),
                    new DetailItem(ApiStudioPages::label('run.field.environment'), $run->getEnvironmentName() ?? ApiStudioPages::label('run.no_environment')),
                    new DetailItem(ApiStudioPages::label('run.field.iterations'), $run->getIterations()),
                    new DetailItem(ApiStudioPages::label('run.field.requests'), $run->getRequestCount()),
                    new DetailItem(ApiStudioPages::label('run.field.passed'), $run->getPassedCount()),
                    new DetailItem(ApiStudioPages::label('run.field.failed'), $run->getFailedCount()),
                    new DetailItem(ApiStudioPages::label('run.field.assertions'), ApiStudioPages::label('run.assertions_counts', ['%passed%' => (string) $run->getAssertionsPassed(), '%failed%' => (string) $run->getAssertionsFailed()])),
                    $run->getDeniedCode() !== null && $run->getStatus() === RunStatus::Denied ? new DetailItem(ApiStudioPages::label('run.field.denied'), ApiStudioPages::label('run.denied', ['%code%' => $run->getDeniedCode()]), badge: 'danger', attributes: ['data-testid' => 'api-studio-run-denied']) : null,
                    // 1.28.0: a failed run stopped by runner.max_run_seconds (time_limit) or an exception (aborted).
                    $run->getDeniedCode() !== null && $run->getStatus() !== RunStatus::Denied ? new DetailItem(ApiStudioPages::label('run.field.stopped'), ApiStudioPages::label('run.stopped.' . ($run->getDeniedCode() === 'time_limit' ? 'time_limit' : 'aborted')), badge: 'danger', attributes: ['data-testid' => 'api-studio-run-stopped']) : null,
                    new DetailItem(ApiStudioPages::label('run.field.started_at'), $run->getStartedAt()->format('Y-m-d H:i:s')),
                    new DetailItem(ApiStudioPages::label('run.field.finished_at'), $run->getFinishedAt()?->format('Y-m-d H:i:s')),
                ]), 'api-studio-run-details'),
            ],
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'api-studio-run'],
        );
    }

    /**
     * @param list<Crumb> $crumbs
     */
    private function formPage(Label $title, ?string $intro, array $crumbs, string $back, FormView $form, ?Action $delete, string $testid): FormPage
    {
        return new FormPage(
            header: new PageHeader($title, $intro, breadcrumbs: $crumbs, back: new BackLink($back, ApiStudioPages::label('action.back'), 'api-studio-back')),
            form: $form,
            submitLabel: ApiStudioPages::label('action.save'),
            cancelHref: $back,
            cancelLabel: ApiStudioPages::label('action.cancel'),
            deleteAction: $delete,
            bundle: ApiStudioPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => $testid],
        );
    }

    private function deleteAction(string $href, FormView $form, string $testid): Action
    {
        return new Action(
            'delete',
            ApiStudioPages::label('action.delete'),
            $href,
            method: 'POST',
            confirm: new Confirm(
                ApiStudioPages::label('action.delete'),
                ApiStudioPages::label('confirm.delete'),
                ApiStudioPages::label('action.delete'),
                cancelLabel: ApiStudioPages::label('action.cancel'),
            ),
            attributes: ['data-testid' => $testid],
            form: $form,
        );
    }

    /**
     * 1.23 `ui.header_actions`: the variant of the create actions of a page header (`primary` button in the default
     * `header` mode, `secondary` entries of the page-actions menu with `page_actions`).
     */
    private function headerVariant(): string
    {
        return $this->pages->headerActionsInPageMenu() ? 'secondary' : 'primary';
    }

    /**
     * 1.23 `ui.header_actions`: `toolbar` (every action a toolbar button, as before) or `split` (UiKit
     * `header_actions`: the page-actions menu).
     */
    private function headerLayout(): string
    {
        return $this->pages->headerActionsInPageMenu() ? 'split' : 'toolbar';
    }

    private function newWorkspaceAction(string $variant = 'primary', string $testId = 'api-studio-new-workspace'): ?Action
    {
        return !$this->permitted('nowo_api_studio_workspace_new', null) ? null : new Action('create', ApiStudioPages::label('action.new_workspace'), $this->url('nowo_api_studio_workspace_new'), variant: $variant, attributes: ['data-testid' => $testId]);
    }

    private function newServiceAction(ApiWorkspace $workspace, string $variant = 'primary'): ?Action
    {
        return !$this->permitted('nowo_api_studio_service_new', $workspace) ? null : new Action('create', ApiStudioPages::label('action.new_service'), $this->url('nowo_api_studio_service_new', ['workspaceId' => $workspace->getId()]), variant: $variant);
    }

    private function newEnvironmentAction(ApiWorkspace $workspace, string $variant = 'primary'): ?Action
    {
        return !$this->permitted('nowo_api_studio_environment_new', $workspace) ? null : new Action('create', ApiStudioPages::label('action.new_environment'), $this->url('nowo_api_studio_environment_new', ['workspaceId' => $workspace->getId()]), variant: $variant);
    }

    /**
     * @param array<string, int|null> $base
     */
    private function newAssertionAction(ApiWorkspace $workspace, array $base, string $variant = 'primary'): ?Action
    {
        return !$this->permitted('nowo_api_studio_assertion_new', $workspace) ? null : new Action('create', ApiStudioPages::label('action.new_assertion'), $this->url('nowo_api_studio_assertion_new', $base), variant: $variant, attributes: ['data-testid' => 'api-studio-new-assertion']);
    }

    private function runsAction(ApiWorkspace $workspace): ?Action
    {
        return $this->runnerEnabled && $this->permitted('nowo_api_studio_run_index', $workspace)
            ? new Action('custom', ApiStudioPages::label('section.runs'), $this->url('nowo_api_studio_run_index', ['workspaceId' => $workspace->getId()]), attributes: ['data-testid' => 'api-studio-runs-link'])
            : null;
    }

    private static function statusBadge(RunStatus $status): string
    {
        return match ($status) {
            RunStatus::Passed  => 'success',
            RunStatus::Failed  => 'danger',
            RunStatus::Denied  => 'warning',
            RunStatus::Running => 'info',
        };
    }

    private function homeCrumb(): Crumb
    {
        return new Crumb(ApiStudioPages::label('brand'), $this->url('nowo_api_studio_dashboard'));
    }

    /**
     * API Studio > Workspaces > workspace (the last one a link unless $linkLast is false).
     *
     * @return list<Crumb>
     */
    private function workspaceCrumbs(ApiWorkspace $workspace, bool $linkLast = true): array
    {
        return [
            $this->homeCrumb(),
            new Crumb(ApiStudioPages::label('page.workspaces'), $this->url('nowo_api_studio_workspace_index')),
            new Crumb($workspace->getName(), $linkLast ? $this->url('nowo_api_studio_workspace_show', ['id' => $workspace->getId()]) : null),
        ];
    }

    /**
     * @return list<Crumb>
     */
    private function serviceCrumbs(ApiWorkspace $workspace, ApiService $service): array
    {
        return [
            ...$this->workspaceCrumbs($workspace),
            new Crumb($service->getName(), $this->url('nowo_api_studio_service_show', ['workspaceId' => $workspace->getId(), 'id' => $service->getId()])),
        ];
    }

    /**
     * Crumbs of a folder path (names only: folders have no page of their own besides their form).
     *
     * @return list<Crumb>
     */
    private function folderCrumbs(?ApiFolder $folder): array
    {
        if (!$folder instanceof ApiFolder) {
            return [];
        }

        return array_map(static fn (ApiFolder $node): Crumb => new Crumb($node->getName()), $folder->getPath());
    }

    /**
     * Whether the current user may use $route ({@see ApiStudioRouteActions}) on $workspace: forbidden actions are not
     * rendered (the controllers enforce them anyway). Without an authorization service every action is shown.
     */
    /**
     * 1.17: badges of the scoped workspaces of a tenant-level list (scope value => label), one label-provider call per
     * page. Empty on a scoped request (every row is of that scope) and with scopes off.
     *
     * @param list<ApiWorkspace> $workspaces
     *
     * @return array<string, string>
     */
    private function scopeBadges(array $workspaces): array
    {
        if (!$this->authorization instanceof ApiStudioAuthorization) {
            return [];
        }

        $scope = $this->authorization->scope();
        if (!$scope->scopes || $scope->hostScope instanceof WorkspaceScope) {
            return [];
        }

        $scopes = [];
        foreach ($workspaces as $workspace) {
            $value = $workspace->getScope();
            if ($value instanceof WorkspaceScope) {
                $scopes[$value->value] = $value;
            }
        }
        if ($scopes === []) {
            return [];
        }

        $labels = $this->scopeLabels?->labels(array_values($scopes), $scope->tenant) ?? [];
        $badges = [];
        foreach (array_keys($scopes) as $value) {
            $label          = $labels[$value] ?? null;
            $badges[$value] = is_string($label) && $label !== '' ? $label : $value;
        }

        return $badges;
    }

    private function permitted(string $route, ?ApiWorkspace $workspace): bool
    {
        if (!$this->authorization instanceof ApiStudioAuthorization) {
            return true;
        }

        $action = ApiStudioRouteActions::actionFor($route);

        return $action instanceof ApiStudioAction && $this->authorization->can($action, $action->needsWorkspace() ? $workspace : null);
    }

    /**
     * @param list<Action|null> $actions
     *
     * @return list<Action>
     */
    private static function actions(array $actions): array
    {
        return array_values(array_filter($actions, static fn (?Action $action): bool => $action instanceof Action));
    }

    /**
     * @param list<DetailItem|null> $items
     *
     * @return list<DetailItem>
     */
    private static function items(array $items): array
    {
        return array_values(array_filter($items, static fn (?DetailItem $item): bool => $item instanceof DetailItem));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function url(string $route, array $params = []): string
    {
        return $this->urlGenerator->generate($route, $params);
    }
}
