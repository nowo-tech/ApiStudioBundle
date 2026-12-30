# Usage

## Table of contents

- [Workspaces](#workspaces)
- [Header actions (1.23)](#header-actions-123)
- [Documenting endpoints](#documenting-endpoints)
- [Demo seed](#demo-seed)
- [Testing requests](#testing-requests)
- [Pre / post request scripts](#pre--post-request-scripts)
- [Auth on services](#auth-on-services)
  - [SOAP services](#soap-services)
- [Folders (1.14)](#folders-114)
  - [Folder sharing hook](#folder-sharing-hook)
- [Tenants and permissions](#tenants-and-permissions)
  - [Plan gate, 404 policy and host routes (1.16)](#plan-gate-404-policy-and-host-routes-116)
- [Workspace scopes (1.17)](#workspace-scopes-117)
  - [Seeding a workspace (1.17)](#seeding-a-workspace-117)
  - [Moving a workspace between scopes (1.17)](#moving-a-workspace-between-scopes-117)
- [Global search](#global-search)
- [Host secrets (1.13)](#host-secrets-113)
- [Personal data and retention (1.24)](#personal-data-and-retention-124)
- [Test cases and collection runs (1.27.0)](#test-cases-and-collection-runs-1270)
- [Events](#events)
  - [Limit checks (1.26)](#limit-checks-126)
- [Using it from a DDD / hexagonal host](#using-it-from-a-ddd--hexagonal-host)
  - [Query and access ports by id (1.19)](#query-and-access-ports-by-id-119)
- [Overriding Twig templates (REQ-TWIG-001)](#overriding-twig-templates-req-twig-001)
  - [Override vs upgrade](#override-vs-upgrade)
  - [Override in the application](#override-in-the-application)
  - [Overridable templates](#overridable-templates)
  - [Forms in the templates (REQ-TWIG-005)](#forms-in-the-templates-req-twig-005)
- [Translations (REQ-I18N)](#translations-req-i18n)
  - [Override in the application](#override-in-the-application-1)
- [Browser console](#browser-console)

## Workspaces

Create a workspace per product, client, or team. Each workspace owns:

- **Services** — API providers (REST/SOAP/GraphQL)
- **Environments** — variable sets (`local`, `staging`, `prod`)
- **Endpoints** — individual operations

## Header actions (1.23)

By default the create actions ("New workspace", "New service", "New environment", "New endpoint", "New folder") are
buttons of the page header row. A host that follows the host application UI-PATTERNS section 3 (page actions in one menu) sets:

```yaml
nowo_api_studio:
    ui:
        header_actions: page_actions   # header (default) | page_actions
```

With `page_actions` every page header uses the UiKit split layout (`PageHeader::actionsLayout: 'split'`): the create
actions (and the other header actions such as Edit or Import) are `View\Action` entries of the page-actions menu, and
the host compact header reads the same `PageHeader` actions. The empty states of the lists keep their primary
"New ..." button. Needs UiKit 2.21+. The data-testid hooks of the actions (`api-studio-new-workspace`,
`api-studio-new-service`, `api-studio-new-endpoint`, `api-studio-new-folder`) do not change.

## Documenting endpoints

For each endpoint you can add:

- Translations per locale (`title`, `description`, `notes`)
- Request examples (headers, query, body)
- Response examples (status, headers, body)

## Demo seed

```bash
php bin/console nowo:api-studio:seed-demo
php bin/console nowo:api-studio:seed-demo --fresh
```

Includes reference catalogs for:

- **JSONPlaceholder** — live REST (no auth)
- **LinkedIn API v2** — profile, UGC posts, organization search
- **Google Cloud Translation** — translate, detect, list languages
- **Catastro (España)** — SOAP `Consulta_CPMRC` / `Consulta_RCCOOR` (OVCCoordenadas) and `Consulta_DNPRC` (OVCCallejero) as raw SOAP envelopes, plus HTTP variants

Configure credentials in **Environments** before calling real APIs.

## Testing requests

Open an endpoint detail page, pick an environment, edit the body if needed, and click **Send request**. Results and timing are shown inline; executions are stored in history.

Before persistence, `HistorySanitizer` redacts sensitive headers (`Authorization`, API keys, cookies, …) and common secret patterns in bodies. See [SECURITY.md](SECURITY.md).

Outbound calls use `nowo_api_studio.ui.request_timeout_seconds` (default **30**). See [CONFIGURATION.md](CONFIGURATION.md) and [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).

## Pre / post request scripts

The console runs Postman-style scripts before a request is sent (pre-request) and after the response arrives
(post-response), with a `pm` object: `pm.environment`, `pm.variables`, `pm.request` (headers, query parameters, body),
`pm.response` (`code`, `json()`, `text()`, and since 1.15 `headers`, `responseTime` and `pm.response.to.*`),
`pm.test` / `pm.expect` (chai BDD subset since 1.15) and `pm.console.log`. `scripts.mode` decides where they run
(see [CONFIGURATION.md](CONFIGURATION.md) and [SECURITY.md](SECURITY.md)):

- `inline` (1.x default, deprecated since 1.15): in the page, with the user's session; stored scripts ask for
  approval first (`scripts.confirm_stored`).
- `sandbox` (1.15, recommended): in an opaque-origin iframe without network, page, cookies or storage. It adds
  `pm.globals` (per workspace), `pm.collectionVariables` (per service), `pm.sendRequest` (sent by the server through
  the console guards, at most `scripts.limits.send_requests` per phase), `require()` of the bundled libraries (`ajv`,
  `chai`, `crypto-js`, `dayjs` / `moment`, `fast-xml-parser`, `lodash`, `uuid`) and scripts on the workspace and
  folders. Pre-request scripts run workspace → service → folders (top level first) → endpoint, post-response scripts
  in the reverse order; each log line names its level.
- `disabled`: no script runs and no script code reaches the browser.

```js
// post-response script
pm.test('created', () => pm.response.to.have.status(201));
pm.test('content type', () => pm.response.to.have.header('Content-Type'));
const items = pm.response.json().items;
pm.test('three items', () => pm.expect(items).to.have.lengthOf(3));
pm.collectionVariables.set('first_id', items[0].id);
pm.sendRequest(`https://api.example.org/items/${items[0].id}`, (err, res) => {
  pm.test('detail', () => {
    pm.expect(err).to.be.null;
    res.to.be.ok;
  });
});
```

Secret variables reach scripts only as their `{{placeholder}}`; responses are masked before a script sees them.
Unattended runs use the server runner (`scripts.server_runner`, off by default: scripts are reported as not run).

## Auth on services

Configure `auth_type` on the service:

- `none`, `basic`, `bearer`, `api_key`, `custom`
- Auth config values support `{{variables}}` from the selected environment

### SOAP services

The service **base URL** is the WSDL URL (variables allowed). The endpoint body selects one of two modes:

| Body | Mode | What is sent |
|------|------|--------------|
| A complete SOAP envelope: XML starting with `<` (an XML declaration and BOM are fine) that contains an `Envelope` element (any prefix: `soap:`, `soapenv:`, `SOAP-ENV:`, none) | **Raw envelope** | The body, after `{{variable}}` substitution as for REST bodies, is POSTed **as-is** to the service URL with a trailing `?wsdl` / `?WSDL` / `?singleWsdl` / `?wsdl=…` removed. The WSDL is **not** downloaded and **ext-soap is not needed**. |
| Anything else (normally a JSON object) | **JSON parameters** | The WSDL is downloaded, ext-soap builds the envelope from the JSON object (`{"param": "value"}` → operation arguments) and calls the `<soap:address location>` of the WSDL. Requires ext-soap. |

The endpoint **SOAP action** field (falls back to the endpoint name) can be a bare operation name (`GetThing`) or a full SOAPAction URI (`http://tempuri.org/Svc/GetThing`, `urn:svc#GetThing`):

- Raw-envelope mode sends it verbatim as the action: `SOAPAction: "<action>"` + `Content-Type: text/xml; charset=utf-8` for a SOAP 1.1 envelope, `Content-Type: application/soap+xml; charset=utf-8; action="<action>"` when the envelope uses the SOAP 1.2 namespace (`http://www.w3.org/2003/05/soap-envelope`). Many servers (e.g. .NET ASMX) only accept the exact SOAPAction URI of the WSDL binding, so use the full URI.
- JSON-parameters mode calls the operation named by the last segment of the value (after `/`, `#` or `:`; a bare name is used as-is); the SOAPAction header comes from the WSDL binding.

Both modes use the same guarded transport: the target URL is checked against the SSRF/private-network guard and `execution_url_allowlist`, connected IPs are re-checked (DNS rebinding), the request timeout and `execution_max_redirects` apply, and a 3xx that is not followed is reported as an error. In raw-envelope mode the result is a **failure** when the response contains a SOAP `Fault` (the usual `HTTP 500` fault; the error message is `SOAP Fault (<faultcode>): <faultstring>`, or `Code/Value` + `Reason/Text` for SOAP 1.2) or when the status is not 2xx; the response status, headers and body (the fault envelope) are kept for display. To call a SOAP endpoint whose address differs from the WSDL URL, set the service base URL to that endpoint (raw-envelope mode does not need a WSDL).

Example (raw envelope, the seeded *Catastro — OVCCoordenadas (SOAP)* → `Consulta_RCCOOR`; base URL `https://ovc.catastro.meh.es/ovcservweb/ovcswlocalizacionrc/ovccoordenadas.asmx?WSDL`, SOAP action `http://tempuri.org/OVCServWeb/OVCCoordenadas/Consulta_RCCOOR`):

```xml
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <SRS xmlns="http://www.catastro.meh.es/">{{catastro_srs}}</SRS>
    <CoorX xmlns="http://www.catastro.meh.es/">-3.69214</CoorX>
    <CoorY xmlns="http://www.catastro.meh.es/">40.41378</CoorY>
  </soap:Body>
</soap:Envelope>
```

Example (JSON parameters, an RPC-style WSDL with operation `Ping(value)`): body `{"value": "hello"}`, SOAP action `Ping`. The JSON object is passed to ext-soap as the operation's **single** argument, which fits RPC operations and wrapped document/literal operations; for document/literal *bare* operations with several parts (such as the Catastro ASMX services) write the envelope instead (raw-envelope mode).

SOAP executions send the same HTTP headers as REST: the service auth (`basic` / `bearer` → `Authorization`, `api_key` → the configured header, default `X-Api-Key`), the service default headers, the endpoint headers and the headers edited in the request console (which replace the service/endpoint defaults, as for REST; auth is applied on top). Header precedence:

1. `Content-Type` and `SOAPAction` are owned by the SOAP transport (`text/xml` + `SOAPAction: "<action>"` for SOAP 1.1, `application/soap+xml; action="<action>"` for SOAP 1.2). A header with one of these names (any case) from the service, endpoint or console is **dropped**, never sent twice or allowed to override them; set the action with the endpoint's **SOAP action** field. The endpoint content type is not used for SOAP.
2. Auth headers override a service/endpoint/console header with the same name.
3. Endpoint headers override service default headers; console headers replace both.

The same headers (without the framing ones) are sent when downloading the WSDL, so WSDLs behind auth work, but only to documents on the **same origin** (scheme, host, port) as the WSDL URL: `<xsd:import>` / `<wsdl:import>` documents on another host are fetched without them so credentials never leak to a third party. Redirects follow `execution_max_redirects`; when a redirect leaves the host, the HTTP client drops `Authorization`/`Cookie` but custom headers (e.g. an API key header) are forwarded, so keep `execution_max_redirects: 0` (default) for credentialed SOAP services unless you trust the redirect targets. API key auth is header-only (there is no query-string variant, for REST or SOAP).

Executions are stored in history with the headers that were sent (framing headers excluded in JSON-parameters mode; included in raw-envelope mode, where they are part of the request you wrote), redacted by `HistorySanitizer` exactly like REST: the auth header, the configured API key header and values of secret environment variables are replaced by `[REDACTED]`, and secret values are masked in the stored SOAP envelope (in both modes).

## Folders (1.14)

With `nowo_api_studio.folders.enabled: true` each service has a tree of folders (up to `folders.max_depth` levels):

- **Create / edit / delete** from the service page (*New folder*, the Folders section) or the folder link in the API
  tree. Deleting a folder moves its subfolders and endpoints up to its parent; nothing else is deleted.
- **Move** endpoints and folders by drag & drop in the API tree (onto a folder = into it; onto an endpoint = before it;
  onto the service row = to the service root), or with the *Folder* select of the endpoint form and the *Parent
  folder* select of the folder form (keyboard alternative). Moves stay inside the service; cycles and the depth limit
  are refused.
- **Inheritance**: a folder's *Authentication* is empty (inherit), `none` (send without auth) or a type with its
  configuration (`basic`: `username`, `password`; `bearer`: `token`; `api_key`: `header`, `value`; use
  `{{variable}}` placeholders for secrets). An endpoint is sent with the nearest folder's explicit auth, else the
  service's. Headers merge service → folders → endpoint, the deepest level winning.
- **Import / export**: Postman item groups become folders with their auth (collection auth on a new service); OpenAPI
  operations go to the folder of `x-api-studio-folder` (`[Users, Admin]`) or of their first tag. Service exports
  write `x-api-studio-folder` and the top-level folder as the first tag. Postman scripts are counted, not imported,
  except in `scripts.mode: sandbox` (1.15) for a user with `workspace.edit_scripts`, where they become the scripts of
  the service, folders and endpoints the import creates.

### Folder sharing hook

```php
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiStudioFolderPermissionCheckerInterface;
use Nowo\ApiStudioBundle\Security\ApiStudioFolderRef;

final class FolderSharing implements ApiStudioFolderPermissionCheckerInterface
{
    public function isFolderGranted(?object $user, ApiStudioAction $action, ApiStudioFolderRef $folder): bool
    {
        // $folder->folderId, ->serviceId, ->workspaceId, ->ancestorIds (top-level first), ->createdBy, ->tenant
        return $this->grants->allows($user, $folder->folderId, $action->value);
    }
}
```

Set it as `security.folder_permission_checker`. It is asked only after the workspace decision and can only deny:
`workspace.view` denied hides the folder, everything below it and their endpoints (404, left out of the tree, lists and
exports); another action denied answers 403 inside the folder. Decisions are memoised per request.

## Tenants and permissions

Since 1.11 a host can give every tenant (organization, team…) its own studio and decide per workspace and per action
who may do what. Everything is opt-in: without configuration the bundle behaves as in 1.10.

```yaml
nowo_api_studio:
    ui:
        path: '/organizations/{organization}/api-studio'
        path_requirements: {organization: '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'}
        locale_scope: none
    tenancy:
        enabled: true
        resolver: App\ApiStudio\OrganizationTenantResolver
    security:
        permission_checker: App\ApiStudio\ApiStudioPermissionChecker
    history:
        scope: user
```

- **Tenant resolver** (`ApiStudioTenantResolverInterface::resolve(Request): ?ApiStudioTenant`): called once per Api
  Studio request after routing; identify only (e.g. read `{organization}`), never authorize. `null` → 404. Commands
  run as a tenant with `ApiStudioTenantContext::runAs()`; `nowo:api-studio:seed-demo --tenant-type=… --tenant-id=…`.
- **Permission checker** (`ApiStudioPermissionCheckerInterface`): `isGranted(?object $user, ApiStudioAction $action,
  ApiStudioSubject $subject)` and `visibleWorkspaceIds(?object $user, ApiStudioTenant $tenant): ?list<int>` (null = all
  of the tenant). Actions: `studio.open`, `workspace.create`, `workspace.view`, `workspace.run`, `workspace.edit`,
  `workspace.edit_scripts`, `workspace.manage`, `workspace.import`, `workspace.export`, `workspace.export_variables`,
  `history.view_all`. Deny unknown actions. `ApiStudioRouteActions::MAP` lists the action of every route (a route
  missing from it answers 404).
- **Outcomes**: a workspace of another tenant, not in `visibleWorkspaceIds()` or without `workspace.view` answers 404;
  viewable without the action 403 (`{"error":"forbidden"}` on `/execute`); `studio.open` denied 404,
  `workspace.create` denied 403. Pages and the Twig function `nowo_api_studio_can('workspace.edit', workspace)` hide
  what is not granted; script fields are left out of the forms without `workspace.edit_scripts`.
- **Events**: `ApiWorkspaceCreatedEvent` (workspace, tenant, user) is dispatched inside the creating transaction — a
  host listener writes atomically with the workspace, and an exception rolls it back; `ApiWorkspaceDeletedEvent` after
  a delete.
- **Migration** (tenancy): `ALTER TABLE api_studio_workspace ADD tenant_type VARCHAR(32) NOT NULL DEFAULT '', ADD
  tenant_id VARCHAR(64) NOT NULL DEFAULT ''`, replace the unique index `api_studio_uniq_workspace_slug` by
  `api_studio_uniq_workspace_tenant_slug (tenant_type, tenant_id, slug)` and add `api_studio_idx_workspace_tenant
  (tenant_type, tenant_id)`; then backfill the tenant of existing workspaces from the host's own data. Existing rows
  start in the instance tenant `('', '')`. `doctrine:migrations:diff` generates the DDL.
- **Defence in depth**: with `tenancy.sql_filter` (default) the Doctrine filter `nowo_api_studio_tenant` is enabled
  during Api Studio requests; it does not cover entities already loaded, DBAL queries or DQL UPDATE / DELETE, which is
  why the controllers check every workspace explicitly.
- **Maintenance commands** (tenancy on): `nowo:api-studio:tenant:orphans [--json]` lists workspaces without a tenant;
  `nowo:api-studio:tenant:move <id> --to-type=… --to-id=… [--dry-run]` moves one (refused when the slug is taken at the
  destination; dispatches `ApiWorkspaceMovedEvent`); `nowo:api-studio:tenant:unsuffix-slugs --tenant-type=…
  --tenant-id=… [--dry-run]` strips `-2`, `-3`… suffixes when the base slug is free in the tenant.
- **Slugs**: leave the slug empty to derive it from the name; new or edited slugs must match
  `^[a-z0-9]+(?:[-_][a-z0-9]+)*$` (≤ 128).

### Plan gate, 404 policy and host routes (1.16)

Three opt-in `security` options let a multi-tenant host drop its own route guard:

```yaml
nowo_api_studio:
    ui:
        path: '/organizations/{organization}/api-studio'
    tenancy:
        enabled: true
        resolver: App\ApiStudio\OrganizationTenantResolver
    security:
        access_checker: App\ApiStudio\SignedInMemberChecker
        permission_checker: App\ApiStudio\OrganizationPermissionChecker
        feature_gate: App\ApiStudio\PlanFeatureGate
        access_denied_response: 404
        host_routes:
            app_api_studio_share: studio.open
```

- **Feature gate** (`ApiStudioFeatureGateInterface`): is Api Studio available at all for this tenant and user (a plan,
  a billing module, a feature flag)? Called on every Api Studio route after the role check, the access checker and
  `studio.open` — so someone who may not open the studio never learns whether its plan includes it — and before the
  controller. Return `true` only when the feature is on. `false` answers the policy below; a gate may also throw its
  own `HttpException` (e.g. an upsell page) instead. No per-request state in the service (worker mode). The plan stays
  hidden only if your permission checker denies `studio.open` to non-members of the tenant: otherwise anyone who passes
  the role check reaches the gate and learns from its answer whether the tenant's plan includes Api Studio.

```php
final readonly class PlanFeatureGate implements ApiStudioFeatureGateInterface
{
    public function __construct(private Plans $plans) {}

    public function isEnabled(?object $user, ApiStudioTenant $tenant, Request $request): bool
    {
        return $tenant->type === 'organization' && $this->plans->includes($tenant->id, 'api_studio');
    }
}
```

- **`access_denied_response`**: `403` (default) keeps the 1.15 answers (hidden or missing → 404, refused → 403).
  `404` turns every refusal on an Api Studio route into the genuine not-found of that route: the permission checker's
  403s, a closed feature gate, the role / access check of a signed-in user and the host's own 403s on its host routes.
  The page is byte for byte the one a missing workspace gets (same body, `Cache-Control: no-store, private`, no
  `Expires`); the console's JSON endpoints answer `{"error":"Endpoint not found."}` with a 404, as for an unknown
  endpoint. Tenancy mismatches were already 404 and stay so under both values. Anonymous users refused by the role or
  access check keep the firewall's answer (usually the login redirect, the same for every URL).
- **`host_routes`**: route name => `studio.open` or `workspace.create`. The host page then goes through the same chain as
  the bundle's routes: enabled check, tenant (no tenant → 404), roles, access checker, `studio.open`, feature gate, the
  action, the policy, `no-store`, the tenant SQL filter and the `ui.path` placeholders as router defaults. Load the
  workspace in the controller with the action it needs: `ApiStudioAuthorization::requireWorkspace($workspace,
  ApiStudioAction::WorkspaceManage)` (404 when hidden, 403 / 404 when refused). A host route that is not listed is not
  guarded by the bundle: keep a test that lists your studio routes.
- `ApiStudioRoutes::isStudioRoute()` / `actionFor()` (service) say which routes are guarded and what they need; tests
  can enumerate the router with it.

## Workspace scopes (1.17)

Workspaces belong to a tenant (1.11). With `scope.enabled` they can also belong to an opaque **host scope** one level
below, e.g. a project (`project:<uuid>`), and the studio can be mounted inside the host's project page. Off by
default: no column, no route, 1.16 behaviour.

```yaml
nowo_api_studio:
    ui:
        path: '/organizations/{organization}/api-studio'          # the organisation studio (tenant level)
    tenancy:
        enabled: true
        resolver: App\ApiStudio\OrganizationTenantResolver
    scope:
        enabled: true
        resolver: App\ApiStudio\ProjectScopeResolver
        access_checker: App\ApiStudio\ProjectScopeChecker
        label_provider: App\ApiStudio\ProjectScopeLabels             # optional
        path: '/organizations/{organization}/projects/{project}/api-studio'
        path_requirements: { project: '[0-9a-f-]{36}' }
        layout_template: 'project/layout.html.twig'                  # the project page with its tabs
        tenant_list: all                                             # or unscoped
```

The existing `routes.yaml` import now also loads a twin of every studio route under `scope.path`
(`nowo_api_studio_scoped_*`); nothing else to import. Lock the scoped prefix in `security.access_control` like the
tenant one.

**Resolver** — identify only (the access checker authorises), from the route, without HTTP types:

```php
use Nowo\ApiStudioBundle\Scope\ScopeResolverInterface;
use Nowo\ApiStudioBundle\Scope\ScopeRouteContext;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;

final class ProjectScopeResolver implements ScopeResolverInterface
{
    public function __construct(private readonly ProjectRepository $projects) {}

    public function resolve(ScopeRouteContext $route, ApiStudioTenant $tenant): ?WorkspaceScope
    {
        $id = $route->parameter('project');
        // Only a project of the request's organisation; null on a scoped route answers 404.
        return $id !== null && $this->projects->belongsTo($id, $tenant->id) ? new WorkspaceScope('project:' . $id) : null;
    }
}
```

**Access checker** — mandatory, deny by default; asked on top of the permission checker for every action in a scope
(tenant-level actions such as `studio.open` / `workspace.create` get `workspaceId: null`):

```php
use Nowo\ApiStudioBundle\Scope\ScopeAccessCheckerInterface;
use Nowo\ApiStudioBundle\Scope\ScopeAccessSubject;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;

final class ProjectScopeChecker implements ScopeAccessCheckerInterface
{
    public function isGranted(?object $user, ApiStudioAction $action, ScopeAccessSubject $subject): bool
    {
        $project = substr($subject->scope->value, strlen('project:'));

        return match ($action) {
            ApiStudioAction::StudioOpen, ApiStudioAction::WorkspaceView, ApiStudioAction::WorkspaceRun,
            ApiStudioAction::WorkspaceExport => $this->members->isMember($user, $project),
            ApiStudioAction::WorkspaceCreate, ApiStudioAction::WorkspaceEdit, ApiStudioAction::WorkspaceManage,
            ApiStudioAction::WorkspaceImport => $this->members->isManager($user, $project),
            default => false,                                   // unknown / sensitive actions: deny
        };
    }

    public function visibleScopes(?object $user, ApiStudioTenant $tenant): ?array
    {
        // Scopes whose workspaces the organisation-level list may show (null = all, [] = none).
        return array_map(static fn (string $id): string => 'project:' . $id, $this->members->projectsOf($user, $tenant->id));
    }
}
```

What the bundle enforces:

- On `/organizations/{organization}/projects/{project}/api-studio/...` every lookup, list, count and the sidebar are
  narrowed to that scope **in the query** (and by the SQL filter); a workspace of another project, another
  organisation or the tenant level answers the same **404** as a missing id. Scopes compare byte-exact
  (`project:A` is not `project:a`).
- `studio.open` / `workspace.view` denied by the scope checker → 404; other actions → 403 (404 with
  `security.access_denied_response: 404`), and their buttons are hidden.
- A workspace created on the scoped mount gets that scope; one created at tenant level has none. The slug is unique
  per (tenant, scope).
- Tenant-level pages (`tenant_list: all`) list unscoped workspaces plus those of `visibleScopes()`, with a badge
  (`label_provider`, else the raw value); opening one asks the scope checker for its scope. `tenant_list: unscoped`
  keeps scoped workspaces out of the tenant level.
- Scoped pages extend `scope.layout_template` and get `nowo_api_studio_scope` (`?WorkspaceScope`); the host layout
  reads its own route attributes (the project) for the tabs.

**Links in overridden templates** — the bundle's templates use `api_studio_path(name, params)`, which targets the twin
route on a scoped request. A host template that overrides a bundle template and still calls `path('nowo_api_studio_…')`
links to the tenant level; switch it to `api_studio_path()`. `nowo_api_studio_scope()` gives the current scope.

### Seeding a workspace (1.17)

`Nowo\ApiStudioBundle\Seed\WorkspaceSeeder` creates or updates one workspace from code — services, endpoints,
environments, plain variables and **secret references by name** — idempotent by natural keys (workspace by
tenant + scope + slug, the rest by slug / key). Additive: nothing the seed does not list is removed. The caller
authorises: the seeder takes the tenant and the scope from the seed.

```php
use Nowo\ApiStudioBundle\Enum\HttpMethod;
use Nowo\ApiStudioBundle\Seed\{EndpointSeed, EnvironmentSeed, SecretReferenceSeed, ServiceSeed, VariableSeed, WorkspaceSeed, WorkspaceSeeder};

$result = $seeder->seed(new WorkspaceSeed(
    slug: 'insurers',
    name: 'Insurers',
    tenant: new ApiStudioTenant('organization', $organizationId),
    scope: new WorkspaceScope('project:' . $projectId),
    services: [new ServiceSeed('mapfre', 'Mapfre', '{{base_url}}', endpoints: [
        new EndpointSeed('quote', 'Quote', HttpMethod::Post, '/v1/quotes'),
    ])],
    environments: [new EnvironmentSeed('prod', 'Production', isDefault: true,
        variables: [new VariableSeed('base_url', 'https://api.mapfre.example')],
        secretReferences: [new SecretReferenceSeed('api_key', 'vault', 'core/mapfre/api-key')],
    )],
));
// $result->workspaceId, ->workspaceCreated, ->attempts, ->created / ->updated counts
```

- **Authorise references per scope**: your secret source receives `ApiStudioSecretRef::$scope` (the workspace's
  scope) with `tenantType` / `tenantId`; resolve `source/id` only for the project it belongs to.
- **No secret values**: a `VariableSeed` is always a plain variable (a `{{secret:…}}` value is refused there); secrets
  are only `SecretReferenceSeed(key, source, id)`, stored as the secret variable `{{secret:<source>/<id>}}` and
  resolved at execute time by your `secrets.source` ([Host secrets](#host-secrets-113)); refused without it.
  Auth settings, headers, bodies and scripts are not seeded. Nothing of the payload is logged (ids and counts only).
- **Concurrency**: one transaction per attempt; seeds of one workspace run one after the other (row lock); two
  writers creating the same workspace are decided by the unique key and the loser updates the winner's row; up to 3
  attempts, then a `ConcurrencyConflict` (`CONFLICT_001`) for a lock conflict ([CONCURRENCY](CONCURRENCY.md)). Inside
  a transaction of yours it runs once and propagates. It refuses to start when the Api Studio manager holds unflushed
  changes.
- `ApiWorkspaceSeededEvent` (ids only) after the commit.

### Moving a workspace between scopes (1.17)

```php
$mover->move($workspaceId, new WorkspaceScope('project:' . $projectId));   // null = back to tenant level
```

`WorkspaceScopeMover` locks the row, changes the scope and dispatches `ApiWorkspaceScopeChangedEvent` after the
commit; a slug already used in the target scope throws `WorkspaceSlugTakenException` (nothing changed). No UI: call
it from your own admin action after your own authorisation.

## Global search

With [SearchKit](https://github.com/nowo-tech/SearchKitBundle) `^1.9` installed (optional: `composer require
nowo-tech/search-kit-bundle`, PHP >= 8.3) and `search_kit.enabled: true`, Api Studio adds three groups to the header
search (palette and results page): **workspaces** and **services** by name, **endpoints** by name, path and HTTP
method (`post charges` finds `POST /v1/charges`). Group keys: `api_studio_workspaces`, `api_studio_services`,
`api_studio_endpoints` (SearchKit's `nowo_search_kit.groups.<key>` switches and priorities apply too).

```yaml
nowo_api_studio:
    search_kit:
        enabled: true
        groups: { workspaces: true, services: true, endpoints: false }
```

Each group is a `Nowo\ApiStudioBundle\Bridge\SearchKit\ApiStudioSearchDefinition`: SearchKit runs the flow (escaped
`LIKE`, at most 100 candidates, the host's `SearchKitEvents::ITEM_VISIBILITY` event, the visible total, `null` on any
refusal).

**Who sees what.** On a search request none of the studio's listeners has run, so each group runs the same chain
itself: the tenant (`tenancy.resolver` / `provider`), then inside that tenant and scope the signed-in user (the
search's viewer must be that user), roles, the access checker, `studio.open` (plus the scope checker's in a scope) and
the feature gate; then the SQL filter (tenant, scope, `visibleWorkspaceIds()`), a byte-exact re-check of every row's
tenant and scope (a look-alike tenant or scope that a case- or accent-insensitive collation matched is dropped),
`workspace.view` per workspace and the folder checker per endpoint, in one batch. Two statements per search (three for
endpoints in folders with a folder checker), whatever the number of rows.

**Org and project scope.** Without a search scope the search runs at tenant level: unscoped workspaces plus those of
the visible scopes (`scope.tenant_list: all`), each scoped row with its scope label as badge (`scope.label_provider`,
one call per search). With a search scope, only workspaces of that exact scope. By default the search scope id must be
the workspace scope value itself (scopes on); anything else shows nothing.

**Results.** Names, the service protocol, the endpoint method and its path cut at `?` / `#`. Never a base URL, header,
auth value, body, script or variable. The endpoint path is *matched* in full, query string included (a viewer of the
endpoint can read it in the studio anyway); only what is *shown* is cut at `?` / `#`.

**Links and recents.** Results link to the tenant-level show pages, also in a project-scoped search when
`scope.tenant_list: all` (the tenant level opens scoped workspaces), with the link parameters the listener gives the
tenant-level search. Recents revalidate (`idField()` / `referenceId()`) without a scope, so the stored URL is the one
SearchKit rebuilds and titles are re-checked on every display. With `scope.tenant_list: unscoped` scoped results link
to their `scope.path` twins instead, which a tenant-level revalidation cannot rebuild: their recents are dropped.

**Host hook.** `Nowo\ApiStudioBundle\Event\ApiStudioSearchContextEvent`, dispatched once per group, viewer and scope
id of a request, before anything is read. A listener can deny, exclude a group (e.g. the project feature is off), map
the search scope to a workspace scope, set the tenant and give the path placeholders of the links. Mirror there what
a host guard of the studio routes decides (it does not run on a search request):

```php
#[AsEventListener]
public function __invoke(ApiStudioSearchContextEvent $event): void
{
    $organization = $this->organizations->current();
    if ($organization === null || !$this->plan->hasApiStudio($organization)) {
        $event->deny();

        return;
    }
    if ($event->searchScope !== null) {                    // the search box sent a project id
        $event->setWorkspaceScope(new WorkspaceScope('project:' . $event->searchScope));
        $event->setRouteParameters(['organization' => $organization->id, 'project' => $event->searchScope]);

        return;
    }
    $event->setRouteParameters(['organization' => $organization->id]);
}
```

Per-row host rules (legal hold, sharing) go in SearchKit's own `ITEM_VISIBILITY` listener: subjects
`api_studio.workspace`, `api_studio.service`, `api_studio.endpoint` with the record id. A link the router cannot build
(a placeholder nobody gave) makes SearchKit log and drop the group. Everything is stateless (worker mode): per-request
values live on the request.

## Host secrets (1.13)

A secret environment variable can hold a **reference to a secret kept by the host** (a vault, a cloud secret manager,
the host's own encrypted store) instead of the value itself. The server resolves it through a host port when a request
is executed; the value is sent to the request target and nowhere else.

1. Implement the port (framework-free: no Doctrine, Symfony or HTTP types) and register it as a service:

```php
namespace App\Infrastructure\ApiStudio;

use App\Domain\Secret\SecretStore;              // your own port / client
use App\Domain\Secret\SecretAccessPolicy;
use Nowo\ApiStudioBundle\Secret\ApiStudioSecretRef;
use Nowo\ApiStudioBundle\Secret\ApiStudioSecretSourceInterface;
use Nowo\ApiStudioBundle\Secret\ApiStudioSecretValue;

final class VaultSecretSource implements ApiStudioSecretSourceInterface
{
    public function __construct(
        private readonly SecretStore $store,
        private readonly SecretAccessPolicy $policy,
    ) {
    }

    public function resolve(ApiStudioSecretRef $ref): ?ApiStudioSecretValue
    {
        // Authorise the exact id per actor, workspace, tenant AND destination origin: null = unknown or not allowed
        // (the request is not sent). Without the origin check an editor could point the service at their own host.
        if ($ref->source !== 'vault'
            || $ref->targetOrigin === null
            || !$this->policy->mayUse($ref->actorId, $ref->tenantType, $ref->tenantId, $ref->workspaceId, $ref->id, $ref->targetOrigin)) {
            return null;
        }

        $value = $this->store->read($ref->id);   // read per call: no cache in a property (worker mode)

        return $value === null ? null : new ApiStudioSecretValue($value);
    }
}
```

2. Point the bundle at it:

```yaml
nowo_api_studio:
    secrets:
        source: App\Infrastructure\ApiStudio\VaultSecretSource
```

3. In an environment, add a variable, tick **Secret** and enter `{{secret:vault/payments-stripe}}` as its value
   (`{{secret:<source>/<id>}}`; `<source>` = `[a-z][a-z0-9_-]{0,31}`, `<id>` = 1–255 characters of
   `[A-Za-z0-9._~:@/-]`, without a leading `/`, an empty segment or a `.` / `..` segment — such ids fail closed). Use
   the variable as usual (`Authorization: Bearer {{stripeKey}}`).

How it behaves:

- **Server only.** The console still gets the `{{stripeKey}}` placeholder; the reference is resolved on `/execute`, per
  execution, after `workspace.run` was granted. `ApiStudioSecretRef` carries `source`, `id`, `variableKey`,
  `workspaceId`, `environmentId`, `tenantType` / `tenantId`, `actorId` (the opaque id of the history rows and events;
  null for anonymous users) and `targetOrigin`, so the host decides per user, workspace, tenant and destination.
- **Bind each secret to its origins.** `targetOrigin` (`scheme://host[:port]`, lower case, default port omitted, IDN
  in punycode, no trailing dot: the host the client connects to) is where the request goes, computed from the service
  base URL before any host secret is substituted; it is null when the base URL itself uses a host secret (deny those
  unless you mean it). The bundle refuses (422 `secret_target_changed`) to send if the origin changed, if any `Host`
  header (stored, service default or console) names another authority than the URL (a shared front end would route the
  request to another application), or if a SOAP WSDL (JSON-parameters mode) names a `soap:address` on another origin. Someone with `workspace.edit` can retarget a service and wait for
  another member to run it: per-actor grants alone do not prevent that, an origin allow-list per secret does.
- **Runners keep host secrets where editors put them.** Without `workspace.edit`, a body, header or query parameter the
  runner changed in the console may not use a host secret variable (422 `override_not_allowed`); the stored templates
  sent back unchanged are fine (CRLF / LF and one leading or trailing line break are not a change). Loading a saved request example that uses one counts as a change.
- **Masked everywhere else.** The value is masked — raw, URL-encoded, JSON-escaped (also `\u` / hex escapes), HTML
  entities, base64 (standard and URL-safe, and `user:secret` for Basic auth) — in the response sent to the browser
  (request URL, headers, body, the echoed response and the error message), in the stored history, and in the bundle's
  log records of the execution; the executed event never carries it (its `host` is null if the value is the host). It
  is never stored: the workspace, exports and history keep the reference. Hashes, truncated or compressed echoes are
  not recognised.
- **Framework HTTP client logs and the profiler.** The framework `http_client` service logs `Request: "GET <full URL>"`
  on the `http_client` Monolog channel at INFO, and the Symfony profiler stores the URL, headers and body in debug. If a
  host secret can travel in a URL, raise that channel to WARNING (e.g. `monolog.handlers.main.channels:
  ["!http_client"]` or a WARNING-level handler for it) and keep the profiler off in production.
- **No redirects.** A request that carries a host secret never follows a redirect, whatever
  `execution_max_redirects` says: the 3xx is returned as is (Symfony would forward custom headers and 307 / 308 bodies
  to another origin).
- **Fail closed.** If the port returns null, throws (its message is never logged or shown) or returns fewer than
  8 bytes, a request that uses the variable is **not sent**: `/execute` answers 422 with `error_code:
  secret_unresolved` and `unresolved_variables`, and a warning is logged with the variable key, the source and the
  workspace id only. A request that does not use it is sent as usual.
- **Only stored values are resolved.** A reference typed into the console as an override is sent as typed, never
  resolved; only variables marked *Secret* are resolved.
- **Without `secrets.source`** (default) nothing changes: a `{{secret:…}}` value is an ordinary secret value, as in
  1.12.
- **Worker mode** (FrankenPHP, kernel kept alive, no resetter): the bundle memoises nothing between executions; your
  port must not either (no value or decision in a service property across requests).
- **Standard and DDD hosts** work the same way: the port only sees ids and strings. A standard host may load its own
  user by `actorId`; a DDD host keeps the policy in its domain and wires an adapter like the one above.

## Personal data and retention (1.24)

Api Studio stores two kinds of personal data:

- **Request history** (`history.scope: user`): who ran each request (`executed_by`, the opaque actor id) plus the
  request and response URL, headers and bodies, which may hold third-party personal data.
- **Folders** (`folders.enabled`): who created each folder (`created_by`).

**Erasure (GDPR art. 17).** `Privacy\ApiStudioPersonalDataEraserInterface::erase($actorId)` deletes the history rows
the actor executed (bodies, headers and error messages go with the row) and anonymises their folders (`created_by`
becomes null; the folder and its content stay, its row version moves so an open edit form answers the usual 409).
**Export (art. 15 / 20).** `Privacy\ApiStudioPersonalDataExporterInterface::export($actorId)` returns metadata only:

```json
{
  "history": [
    {"id": 812, "endpoint_id": 14, "method": "POST", "url": "https://api.example.com/orders?api_key=[REDACTED]", "status": 201, "executed_at": "2026-11-20T09:12:44+00:00"}
  ],
  "folders_created": [
    {"id": 3, "name": "Invoices", "service_id": 5, "created_at": "2026-10-02T15:00:00+00:00"}
  ]
}
```

Request / response bodies, headers and error messages are **never** exported (owner decision 2026-11-26: they may
hold third-party data and secrets); the URL is masked again on the way out (secret-like query names, userinfo
passwords). Both ports compare the actor id byte-exact and read in keyset pages.

**With UserKit** (`nowo-tech/user-kit-bundle` ^1.12) nothing else is needed: the eraser `api_studio` (priority 150,
before host identity erasers) and the export section `api_studio` are registered together, unless
`personal_data.enabled: false`. The eraser covers the actor id of the identifier the user had when the erasure started
(`ErasureRequest::identifier()`) and of the current one; a host `history.actor_resolver` gives its own id. Ids may
hold spaces, control characters and any UTF-8 character (the default id is `u:` + the raw identifier); only NUL,
invalid UTF-8 and ids longer than 128 characters are refused, and the bridges log such an id by class and skip it.

- **Host `actor_resolver`:** derive the id from an immutable key (the user id). The eraser asks the resolver with the
  user as it is at priority 150: a host eraser with a higher priority that anonymises the field the resolver reads makes
  Api Studio miss the rows. Keep such erasers below 150, or resolve by id.
- **Same connection as UserKit** (standard host): the batches are savepoints of UserKit's transaction; a lock conflict
  rolls the whole erasure back.
- **Another connection** (dedicated `entity_manager` on its own connection): each page commits on its own, before
  UserKit commits. If a later eraser fails and UserKit rolls back, the Api Studio rows stay erased; running the erasure
  again completes it (idempotent).

**Without UserKit** (DDD host), call the ports with the ids of `ApiStudioHistoryScope::actorIdsOf($user)`:

```php
foreach ($historyScope->actorIdsOf($user) as $actorId) {
    $eraser->erase($actorId);      // ApiStudioErasureResult: historyRowsDeleted, foldersAnonymised
}
```

**Retention.** `history.retention_days` (default 90, `0` = keep forever) applies when the host runs the purge:

```bash
# cron, e.g. nightly; --max-batches bounds one run, --dry-run only counts
bin/console nowo:api-studio:history:purge --max-batches=200
```

```php
// Messenger (e.g. from a Symfony Scheduler schedule); idempotent, safe to redeliver
$bus->dispatch(new \Nowo\ApiStudioBundle\Privacy\PurgeApiStudioHistory());
```

The handler is registered when symfony/messenger is installed; route the message to an async transport if you like.
**Use a bus without the `doctrine_transaction` middleware** for this message (on the Api Studio connection): the purge
commits batch by batch and refuses to start inside a transaction; the handler then logs an error and throws
`UnrecoverableMessageHandlingException` (no retry, straight to the failure transport).
A lock conflict that outlasts the purge's own 3 attempts per batch is thrown, so your retry strategy (or the failure
transport) takes over. Each batch deletes by primary key in its own short transaction, oldest rows first, and never
waits on rows being written now. The purge refuses to run inside an open transaction.

## Test cases and collection runs (1.27.0)

Off by default; turn it on with `nowo_api_studio.runner.enabled: true` and migrate (three tables, see
[UPGRADING](UPGRADING.md#to-1270)).

**Assertions.** *Endpoint → Assertions* (`workspace.edit`) holds the endpoint's test cases, evaluated on every answer of
the console (the execute JSON gains `assertions`, the console log lists `✓` / `✗` lines) and of every collection run:

| Type | Target | Operators |
|------|--------|-----------|
| `status` | – | equals, not equals, less than, greater than |
| `header` | header name | exists, not exists, equals, not equals, contains, matches |
| `body` | – | contains, not contains, equals, matches |
| `json_path` | `$.items[0].id`, `$..id`, `$.items[*]` (no filters / scripts) | exists, not exists, equals, not equals, contains, matches, count equals, less than, greater than |
| `xpath` | XPath 1.0 on XML / SOAP (prefixes of the document are bound; `//s:Code`) | exists, not exists, equals, not equals, contains, matches, count equals |
| `json_schema` | – (the schema is the expected value) | valid |
| `response_time` | – | less than (ms) |

Definitions are checked on save (expression, pattern, schema); at most `runner.max_assertions_per_endpoint`. Evaluation
is bounded and never fetches anything: XML with a DOCTYPE is refused, no entity or network access; JSON Schema is a
draft 2020-12 subset with local `#` references only (a remote `$ref` is refused, `format` is an annotation); bodies
over 2 MiB, more than 10,000 nodes or 100,000 schema steps stop with an error code. Since 1.28.0 the assertions of one
response have a wall-clock budget (`runner.assertion_time_limit_ms`, default 2000 ms; past it: `too_complex`); XPath
is not evaluated on an XML document of more than `runner.assertion_max_xml_nodes` nodes (default 5000) or
`runner.assertion_max_xml_bytes` bytes of text (default 256 KiB), nor with more than 64 namespace declarations in
scope on an element or a namespace URI longer than 2 KiB (`too_large`), and costly expressions are refused (`namespace`, `following` / `preceding` axes, sibling axes outside a predicate, predicates nested
deeper than 2, `|`, `ancestor` axes or absolute paths inside a predicate, more than one `..` / `parent::` / sibling /
`//` / `descendant::` step inside the predicates, or any with nested predicates). Results carry masked excerpts only.

**Runs.** *Service → Run* (`workspace.run`) runs every enabled endpoint of the service or of one folder, in tree order,
1 to `runner.max_iterations` times, with an optional environment and *stop at the first failure*. A request with
assertions passes when all of them pass; one without passes on a 2xx/3xx answer. Pre / post request scripts are not
run by a collection run (use assertions). Each request takes the console's
path (allowlist, SSRF guard, no redirect, size cap, host secrets per request), is written to the request history with
its actor, and asks the host's `ApiRequestRunCheckEvent` (`collection_run`) first. *Workspace → Runs* lists the runs
(per user with `history.scope: user` and no `history.view_all`); a run page offers `report.json` and `report.xml`
(JUnit). Runs from the pages execute inside the HTTP request: keep `runner.max_requests_per_run` (endpoints ×
iterations) within your request time limit and use the command for long runs. Optional (1.28.0, off by default):
`runner.max_concurrent_runs` refuses a start while the actor already has that many runs running in the workspace, and
`runner.max_run_seconds` stops a run before its next request once the time is spent (status `failed`, code
`time_limit`). A run interrupted by an error is finished `failed` with the code `aborted`.

```bash
php bin/console nowo:api-studio:run payments --service=orders --environment=staging --iterations=2 \
    --reporter=junit --output=var/api-studio-run.xml [--folder=12] [--bail] \
    [--tenant-type=org --tenant-id=acme] [--scope=project:alpha] [--as=u:ci-bot]
php bin/console nowo:api-studio:runs:purge [--dry-run] [--max-batches=10]
```

The command finds the workspace by slug in exactly the given tenant and scope (tenancy / scopes on). Without `--as` it
runs as the operator (no actor, like the other commands); with `--as` the host permission checker must grant
`workspace.run` to that actor id (else "not found"), and the run, its history rows, the run check and the host secrets
see that actor. The host folder checker is not asked in the CLI. Exit codes: `0` passed, `1` failed or stopped by the
run check, `2` refused before anything was sent. Listen to `ApiRunCompletedEvent` for notifications. There are no
scheduled runs: schedule the command from your own cron / CI.

## Events

Every event is dispatched through the Symfony event dispatcher (event name = class name).

| Event | When | Carries |
|-------|------|---------|
| `ApiWorkspaceCreatedEvent` | Workspace created from the studio, after its flush and **inside** the transaction (a listener exception rolls the workspace back) | `workspace` (entity), `tenant`, `user`; since 1.12 also `workspaceId`, `slug`, `actorId`; 1.17 `scope` |
| `ApiWorkspaceCreatedCommittedEvent` (1.12) | The same workspace, **after the commit** | `workspaceId`, `slug`, `tenant`, `actorId`; 1.17 `scope` |
| `ApiWorkspaceDeletedEvent` | After a workspace was deleted | `workspaceId`, `tenant`; 1.17 `scope` |
| `ApiWorkspaceMovedEvent` | `nowo:api-studio:tenant:move` moved a workspace | `workspaceId`, `from`, `to` |
| `ApiServiceCreateCheckEvent` (1.26) | Before services are written, inside the write unit; vetoable ([Limit checks](#limit-checks-126)) | `workspaceId`, `tenant`, `count`, `source`, `actorId`, `scope`; `serviceCount()`, `deny()` |
| `ApiRequestRunCheckEvent` (1.26) | Before a request is sent; vetoable ([Limit checks](#limit-checks-126)) | `endpointId`, `serviceId`, `workspaceId`, `tenant`, `actorId`, `source`; `deny()` |
| `ApiWorkspaceMoveCheckEvent` (1.26) | Before a tenant move or a scope change, inside its write unit; vetoable ([Limit checks](#limit-checks-126)) | `workspaceId`, `fromTenant`, `toTenant`, `fromScope`, `toScope`, `movedServices`, `source`, `actorId`; `serviceCount()`, `deny()` |
| `ApiWorkspaceSeededEvent` (1.17) | `WorkspaceSeeder` committed a seed | `workspaceId`, `tenant`, `scope`, `created` |
| `ApiWorkspaceScopeChangedEvent` (1.17) | `WorkspaceScopeMover` committed a scope change | `workspaceId`, `tenant`, `from`, `to` (scope values, null = tenant level) |
| `ApiStudioResourceChangedEvent` (1.12) | After a flushed create / update / delete / import of a workspace, service, endpoint (incl. its documentation), environment, the variables of an environment, or a request / response example | `resourceType`, `resourceId`, `workspaceId`, `action`, `actorId` |
| `ApiRequestExecutedEvent` (1.12) | After the console (since 1.27.0 also a collection run) executed a request and stored its history row | `endpointId`, `serviceId`, `workspaceId`, `environmentId`, `historyId`, `method`, `host`, `statusCode`, `durationMs`, `success`, `actorId` — never the path, query, headers, bodies or variable values |
| `ApiRunCompletedEvent` (1.27.0) | Once per finished collection run, after its run row was written | `runId`, `workspaceId`, `tenant`, `serviceId`, `folderId`, `environmentId`, `source` (`ui` / `cli`), `status` (`passed` / `failed` / `denied`), the request and assertion counts, `actorId` — no names, URLs, bodies or assertion values |

Since 1.19 every event above also carries `occurredAt` (`DateTimeImmutable`, when the bundle built it, right before the
dispatch), and `ApiWorkspaceCreatedEvent::$workspace` / `$user` are deprecated (read the ids).

`actorId` is the same opaque id history rows record (`history.actor_resolver`, else `u:` + the user identifier, hashed
beyond 62 characters); null for anonymous users. Use the in-transaction `ApiWorkspaceCreatedEvent` for host rows that
must be atomic with the workspace, and the committed / changed / executed events for outboxes, audit logs, search
indexes and anything that talks to another system.

### Limit checks (1.26)

Three vetoable events let a host enforce its plan limits (services per tenant, runs per month, ...) on every path,
without a list of routes (AS-LIMITS-1). They carry ids and scalars only, and `deny(string $reason)` takes a short code
(`[a-z0-9_.-]`, at most 64 characters) for logs and JSON answers; the pages show the bundle's translated message
(`limit.service_create_denied`, `limit.request_run_denied`, `limit.workspace_move_denied`), never the code. Without a
listener there is no limit.

| Event | Asked by | Carries | A refusal |
|-------|----------|---------|-----------|
| `ApiServiceCreateCheckEvent` | *New service* (`source` `new_service`, `count` 1), workspace OpenAPI / Postman import (`import_openapi` / `import_postman`, 1 per document; an import **into** a service adds none and asks nothing), `WorkspaceSeeder::seed()` (`seed`, the services the seed adds; none: not asked), `nowo:api-studio:seed-demo` (`demo_seed`, the demo services missing) | `workspaceId` (null only for the demo's new workspace), `tenant`, `count`, `source`, `actorId`, `scope` | form again `422` + error flash; import page `422` + error flash; the seeder throws `ApiStudioLimitDeniedException` (rolled back, not retried); the command fails |
| `ApiWorkspaceMoveCheckEvent` | `nowo:api-studio:tenant:move` (`tenant_move`), `WorkspaceScopeMover::move()` (`scope_mover`), inside the move's write unit after the workspace row is locked, before anything moves (a `--dry-run` asks nothing) | `workspaceId`, `fromTenant`, `toTenant`, `fromScope`, `toScope`, `movedServices`, `source`, `actorId` | nothing moves; the command fails with the reason; the mover throws `ApiStudioLimitDeniedException` |
| `ApiRequestRunCheckEvent` | console `execute` (`console`), browser `pm.sendRequest` (`script`), server runner `pm.sendRequest` of a run with `ScriptRunRequest::$target` (`server_script`), each request of a collection run (`collection_run`, 1.27.0: run pages and `nowo:api-studio:run`) | `endpointId`, `serviceId`, `workspaceId`, `tenant`, `actorId`, `source` | nothing sent, no history row; JSON `403` `{"error": "<translated message>", "code": "<reason>"}`; the server runner hands the script `{error: 'pm.sendRequest: …'}` (it does not throw) |

A collection run asks before each of its requests; a refusal stops the run (status `denied`, the request reported
`denied`, the code shown on the run page and in the reports, the remaining requests not sent).

`ApiServiceCreateCheckEvent` is dispatched inside the write unit, before the flush, for every source: one transaction
that has locked the workspace row first (*New service*, the imports, the seed API; the demo command runs in one
transaction too and asks before it writes or removes anything). A refusal rolls the unit back. A refused *New service*
is never attached to the workspace, so no later flush of the request writes it.

**`serviceCount()` (the host application Q4).** `ApiServiceCreateCheckEvent::serviceCount()` returns the services the tenant stores now
(every scope; without tenancy every service), before this write: compare `serviceCount() + $event->count` with the
limit. `ApiWorkspaceMoveCheckEvent::serviceCount()` returns the target tenant's (for a tenant move compare
`serviceCount() + $event->movedServices`; a scope change keeps the tenant). It is lazy (counted on the first call only)
and locked per tenant inside the write unit until the write commits, so two creates in one tenant racing for the last
free place are counted one after the other and never exceed the limit: a transaction-scoped advisory lock on PostgreSQL;
on MySQL / MariaDB the tenant's workspace rows (`FOR UPDATE`) plus a locking read of the services of exactly those
workspaces. There two creates in two workspaces of one tenant may instead deadlock: one fails with a lock conflict (409
`CONFLICT_001` on a page, `isRetryable()` on an import; the seeder retries it) and nothing of it is written. Keep the
listener fast (no remote call while it holds the count): the locks last until the write commits.

**Other tenants never wait (audit ZHO-L1).** On MySQL / MariaDB the bundle's own write units (*New service*, the imports,
the seeder, the demo seed, the tenant and scope moves) open their transaction at READ COMMITTED, only when a check
dispatcher is wired (without one they keep your default isolation and send no extra statement)
(`SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, that transaction only; the session's level is untouched). InnoDB then
locks the counted tenant's rows only, no index gap, so another tenant's service or workspace insert goes on while the
count is held. Two exceptions keep REPEATABLE READ (the server default), where InnoDB also locks the gaps around the
tenant's rows and another tenant's insert into a workspace whose id falls between them waits until the commit (or gets a
409): a unit that runs inside a transaction your code already opened (the bundle never changes the isolation level of
your transaction; open it at READ COMMITTED yourself if that matters), and a server with `binlog_format=STATEMENT`
(which refuses InnoDB writes at READ COMMITTED). **Without tenancy** the count locks every workspace row: the counting
writes of the whole instance (creates, imports, seeds, moves) and the workspace edits run one after the other while a
listener counts, which is fine for a single-tenant host. The request's tenant SQL filter never narrows the count. Called on an event a host built itself without an
entity manager, it throws `LogicException`. `ApiRequestRunCheckEvent` is
dispatched after the request was authorised and validated, before any host secret is resolved: a `400` / `404` / `422`
answer of the route comes first and asks nothing.

Moves are not creates: `nowo:api-studio:tenant:move` and `WorkspaceScopeMover` ask `ApiWorkspaceMoveCheckEvent`, never
`ApiServiceCreateCheckEvent`. A host that limits per tenant or scope refuses there, and keeps its own counters in step on
`ApiWorkspaceMovedEvent` (tenant move) and `ApiWorkspaceScopeChangedEvent` (scope change).

```php
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class ApiStudioPlanLimits
{
    public function __construct(private readonly PlanLimits $limits) {}

    #[AsEventListener]
    public function onServiceCreate(ApiServiceCreateCheckEvent $event): void
    {
        if ($event->serviceCount() + $event->count > $this->limits->maxServices($event->tenant->key())) {
            $event->deny('plan_limit');
        }
    }

    #[AsEventListener]
    public function onMove(ApiWorkspaceMoveCheckEvent $event): void
    {
        if (!$event->fromTenant->equals($event->toTenant)
            && $event->serviceCount() + $event->movedServices > $this->limits->maxServices($event->toTenant->key())) {
            $event->deny('plan_limit');
        }
    }

    #[AsEventListener]
    public function onRun(ApiRequestRunCheckEvent $event): void
    {
        if (!$this->limits->allowsRun($event->tenant->key())) {
            $event->deny('plan_limit');
        }
    }
}
```

A server script run is checked only when the host names its endpoint: **pass a target** on the server runner. Since
1.27.0 (the host application Q-AS-1) a run without a target **fails closed** when a listener of `ApiRequestRunCheckEvent` is wired:
every `pm.sendRequest` of the run is refused with the same generic message as a denied check (code
`run_target_missing`) and the runner logs one `warning` per run (`reason: run_target_missing`). Without such a listener
(or without an event dispatcher) the run sends unchecked and logs a `notice` once per run, as before. A refused call is
not sent; the script gets `{error: 'pm.sendRequest: …', code: '…'}`.

```php
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunRequest;
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;

$runner->run(new ScriptRunRequest($scripts, /* ... */ target: new ScriptRunTarget($endpointId, $serviceId, $workspaceId, $tenant, $actorId)));
```

## Using it from a DDD / hexagonal host

Api Studio is a self-contained bounded context: its nine entities are bundle-owned and reference the host only through
the tenant value object (`tenant_type` / `tenant_id` strings) and the opaque actor id. Both kinds of host are supported.

**Standard Symfony host (default, zero configuration).** The entities are mapped on the default entity manager, the
controllers flush it for the studio's own writes (admin UI, explicitly triggered by the user), the security user is
whatever your firewall returns, and listeners may use the entities on the events.

**DDD / hexagonal host (opt-in).**

```yaml
doctrine:
    dbal:
        connections:
            default: { url: '%env(DATABASE_URL)%' }
            api_studio: { url: '%env(DATABASE_URL)%' }   # same database is fine; a separate connection keeps transactions apart
    orm:
        default_entity_manager: default
        entity_managers:
            default:
                connection: default
                mappings: { App: { type: xml, dir: '%kernel.project_dir%/config/doctrine', prefix: 'App\Domain' } }
            api_studio:
                connection: api_studio

nowo_api_studio:
    entity_manager: api_studio             # 1.12: entities, tenant filter, flushes and resets on this manager only
    history:
        actor_resolver: App\Infrastructure\ApiStudio\ActorResolver    # opaque public id, no e-mail in the tables
    security:
        permission_checker: App\Infrastructure\ApiStudio\PermissionChecker   # decide by $subject->workspaceId
    tenancy:
        enabled: true
        provider: App\Infrastructure\ApiStudio\TenantProvider          # 1.12: request-free ApiStudioTenantProviderInterface
```

- The bundle never flushes, clears or resets your manager: Api Studio writes go to `api_studio` only, and the recovery
  of a closed manager on the next request (FrankenPHP worker mode, no services resetter needed) resets `api_studio`
  only. The entities are not mapped on your managers even with `auto_mapping: true`, and the bundle prepends nothing
  into your ORM configuration (no phantom `default` manager; your `default_entity_manager` stays yours).
- Permission checkers receive `ApiStudioSubject` with `workspaceId` (1.12) next to the entity: store grants by id.
  Since 1.19 the subject (and the scope checker's `ScopeAccessSubject`) also carries `actorId`, the opaque id of the
  user, so a checker needs neither the user object nor the entity (`$subject->workspace` is deprecated).
- The tenant comes from your application context through `ApiStudioTenantProviderInterface::current()` (no HTTP
  request in your port). Read it per call; do not cache it in a property (worker mode).
- React to the id events (`ApiWorkspaceCreatedCommittedEvent`, `ApiStudioResourceChangedEvent`,
  `ApiRequestExecutedEvent`) from an infrastructure listener and translate them into your own domain events or outbox
  rows. They fire after the bundle's commit; when your own code wraps the request in an outer transaction, they fire
  after the bundle's (nested) commit, before yours.
- A "host controls the transaction" mode does not apply here: every write comes from the studio's own UI controllers,
  never from a host command handler. The dedicated manager is the DDD path.
- `sync-schema` and the `tenant:*` commands use the configured manager.

### Query and access ports by id (1.19)

Read and check workspaces from your own code without DQL over the bundle's tables and without loading its entities
(scalar reads on the bundle's manager). Both are autowirable interfaces; both are stateless (worker mode).

```php
use Nowo\ApiStudioBundle\Query\ApiWorkspaceCriteria;
use Nowo\ApiStudioBundle\Query\ApiWorkspaceQueryInterface;
use Nowo\ApiStudioBundle\Query\ApiWorkspaceSort;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiWorkspaceAccessInterface;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;

$tenant = new ApiStudioTenant('organization', $organizationPublicId);

// Lists and counts: the tenant is the only boundary, so narrow to what the user may see yourself.
$page = $workspaces->find(ApiWorkspaceCriteria::forTenant($tenant)
    ->withIds($myGrants->workspaceIdsOf($userId))   // [] matches nothing
    ->matching($search)                              // literal, case-insensitive, name or slug
    ->sortedBy(ApiWorkspaceSort::UpdatedAt, true)
    ->onPage($pageNumber, 25));                      // $page->items (ApiWorkspaceView), $page->total, $page->pages()

// A route guard that only has an endpoint id: its workspace, in that tenant (null otherwise).
$workspaceId = $workspaces->workspaceIdOfEndpoint($tenant, $endpointId);

// Access by ids: your user object, or the opaque actor id ('u:' + identifier, or your history.actor_resolver id).
$allowed = $workspaceId !== null && $access->isGranted('u:' . $userIdentifier, ApiStudioAction::WorkspaceRun, $tenant, $workspaceId);
```

- **Exact keys**: tenants, scopes and ids compare exactly, in SQL and again in PHP (`ACME` is not `acme`, a padded
  value is not the value). Without `tenancy.enabled` only the instance tenant `ApiStudioTenant::instance()` has
  workspaces; without `scope.enabled` every workspace is at tenant level.
- **`ApiWorkspaceAccessInterface`** runs, in order and each only able to refuse: the workspace in that tenant,
  `visibleWorkspaceIds()` (user objects), the scope checker for a scoped workspace (deny by default), the permission
  checker for `workspace.view` then the action, with `ApiStudioSubject::forWorkspaceId()` (no entity; `actorId` set).
  With an actor id string the checkers receive `$user = null`: decide on `$subject->actorId`. The request-level gates of
  the studio routes (roles, `access_checker`, `feature_gate`, `studio.open`) are not part of it; tenant-level actions
  are refused.
- **Requires `security.permission_checker`**: without one (the default checker grants everything in the studio, behind
  its route gates) `ApiWorkspaceAccessInterface` refuses every call, for every user and id, and logs a warning.
- **No oracle**: an unknown id, another tenant, a look-alike, an unusable actor id, a refusal and a failure (logged
  with its class only) give the same `false` / `null`.
- **Short pages**: on a case- or accent-folding collation, `find()` applies the limit in SQL before the exact PHP
  re-check, so a page can hold fewer items than the limit while later pages still have matches; `total` is exact.
  Page on until `pages()`.
- **A snapshot** (REQ-RUNTIME-003): an answer holds as of the call. The studio's controllers check again on every
  request, so a grant you revoke applies to the next request.
- Inside an Api Studio request the tenant SQL filter is on too: it can only narrow the answers to that request's tenant.

## Overriding Twig templates (REQ-TWIG-001)

Bundle templates use the **`@NowoApiStudioBundle`** namespace (`src/Resources/views/`). The pages follow the UiKit page
contract (REQ-UI-003): each one extends a UiKit scaffold and fills data blocks; the page list, view models and blocks
are in [TEMPLATES.md](TEMPLATES.md).

### Override vs upgrade

Twig overrides and package upgrades pull in opposite directions; pick the shallowest depth that does the job:

| Depth | How | Customisation | On bundle version bump |
| --- | --- | --- | --- |
| **Preferred — no Twig fork** | `nowo_ui_kit.layouts.admin` (your layout or a one-file bridge), `nowo_ui_kit.theme` (classes, attributes, partials, `--nowo-ui-*` tokens, `theme.bundles.NowoApiStudioBundle`), `nowo_api_studio.ui.layout_template` for an Api Studio-only layout | Host chrome + look and feel of every Api Studio page | Vendor templates and fixes apply automatically; no app Twig to re-touch |
| **Surgical override** | Copy one partial (e.g. `_sidebar_tree.html.twig`) or a thin page that `extends` the bundle page and overrides one block with `{{ parent() }}` | One concern | Only that file is frozen; the rest of the UI still upgrades |
| **Full-file override** | Copy a page into `templates/bundles/NowoApiStudioBundle/<subpath>` | Total control | That `<subpath>` is **frozen** |

**Freeze rule:** an application file at the override path always wins and will **not** pick up vendor changes for that
path until you remove it or merge it by hand. Full-file overrides are an escape hatch for deep redesigns, not the
default integration path.

**Recovering upstream after a freeze:** delete (or rename aside) the app override, clear the cache
(`php bin/console cache:clear`), diff your copy against the new vendor file under
`vendor/nowo-tech/api-studio-bundle/src/Resources/views/<subpath>`, and re-apply only surgical customisations if still
needed.

Renaming or removing a published `<subpath>` or data block is a breaking change, announced in
[UPGRADING.md](UPGRADING.md) (see "Template contract").

### Override in the application

1. Find the `<subpath>` in the table below (path relative to `src/Resources/views/`).
2. Create `templates/bundles/NowoApiStudioBundle/<subpath>` in the application (same relative path and file name).
3. Prefer the smallest file. Example (surgical): a custom API tree, everything else keeps upgrading:

   ```twig
   {# templates/bundles/NowoApiStudioBundle/_sidebar_tree.html.twig #}
   {# copied from vendor/nowo-tech/api-studio-bundle/src/Resources/views/_sidebar_tree.html.twig, then edited #}
   ```

   Variables of each template are documented in its header comment and in [TEMPLATES.md](TEMPLATES.md).
4. Clear the cache in dev if needed: `php bin/console cache:clear`.
5. Treat the file as a fork of that `<subpath>` (freeze rule above).

Symfony searches `templates/bundles/NowoApiStudioBundle/` before the bundle views (`TwigPathsPass` appends the bundle
path to the namespace), so overrides always win. The namespace is registered only when the bundle is enabled
(`nowo_api_studio.enabled`, see [CONFIGURATION.md](CONFIGURATION.md)).

### Overridable templates

| Subpath | Purpose |
| --- | --- |
| `dashboard/index.html.twig` | Dashboard (UiKit `page/dashboard`: KPI tiles + workbench with the projects card) |
| `workspace/index.html.twig` | Workspace list (`page/list`) |
| `workspace/show.html.twig` | Workspace (`page/show`: details, service collections, import / export) |
| `workspace/form.html.twig` | Create / edit workspace (`page/form`, delete zone) |
| `service/index.html.twig` | Service list (`page/list`) |
| `service/show.html.twig` | Service (`page/show`: details, endpoints with saved requests, variables, imports) |
| `service/form.html.twig` | Create / edit service (`page/form`, type-to-confirm delete) |
| `endpoint/index.html.twig` | Endpoint list (`page/list`) |
| `endpoint/show.html.twig` | Request console (`page/show`) |
| `endpoint/form.html.twig` | Create / edit endpoint (`page/form`, documentation per locale) |
| `environment/index.html.twig` | Environment list (`page/list`) |
| `environment/show.html.twig` | Environment (`page/show`: variables, exports) |
| `environment/form.html.twig` | Create / edit environment (`page/form`, delete zone) |
| `import_export/hub.html.twig` | Import / export hub (`page/show`) |
| `import_export/import.html.twig` | Import form (`page/form`) |
| `import_export/_workspace_panel.html.twig` | Workspace import / export card |
| `_workbench.html.twig` | Workbench: API tree beside the page content |
| `_sidebar_tree.html.twig` | API tree and filter |
| `_sidebar_endpoints.html.twig` | Endpoints and saved requests of one service in the tree |
| `_endpoint_expandable_list.html.twig` | Expandable endpoint rows with saved requests |
| `_service_collection_list.html.twig` | Collapsible services (endpoint collections) |
| `_service_kebab_menu.html.twig` | Service actions menu (UiKit kebab) |
| `_service_dialog_shell.html.twig` | The empty remote dialog of the service Import / Delete (content loaded on open) |
| `_variable_catalog.html.twig` | Workspace variable catalogue |
| `_styles.html.twig`, `_scripts.html.twig` | Api Studio asset tags |
| `_legacy_layout.html.twig` | Deprecated bridge for a pre-1.10 layout (removed in 2.0) |

**Layout chain (REQ-UI-003):** pages extend a UiKit scaffold, which extends `page.layout` = `ui.layout_template` when set,
else `nowo_ui_kit.layouts.admin`. Api Studio assets stack in `nowo_ui_styles` / `nowo_ui_scripts` after
`{{ parent() }}`; overrides of those blocks must keep `{{ parent() }}`.

Protect the UI with Symfony `access_control` on the configured path (default `/api-studio`). See [CONFIGURATION.md](CONFIGURATION.md) (`security.access_roles`, `security.allow_unauthenticated`).

### Forms in the templates (REQ-TWIG-005)

Every control in the API Studio views is a Symfony Form view built from a **FormKit type** (profile `api_studio`, `#[FormKitConfig]` + `FormOptionsTrait`, REQ-TWIG-005 rule 11 — editors, imports, CSRF-only deletes, client-side controls, tester rows); the templates never contain raw `<form>` / `<input>` / `<select>` / `<textarea>` markup (`make check-no-raw-html-form`, part of `release-check`):

- **Editors** (workspace, service, endpoint, environment, import): FormKit-configured types rendered with `form_start`, the child loop (`{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}{% endif %}{% endfor %}`) and `form_end`.
- **Delete buttons:** `CsrfOnlyType` (flat `_token`, token id `delete<id>`) built by the controllers and passed to the page as the `FormView` of the UiKit delete `Action` (form page delete zone, behind the UiKit confirm dialog; the service form also carries `confirmation`). `api_studio_csrf_form(action, csrfTokenId)` stays available for host templates. The controllers validate the POST with the same type.
- **Layout partials** build their own forms: `api_studio_tree_filter_form()` (sidebar filter) and `api_studio_service_modal_forms()` (export / import format radios, `import_file_form` upload, service delete confirmation).
- **Endpoint tester** (`endpoint/show.html.twig`): the controller always passes `testerForm` (`EndpointTesterFormFactory`, unmapped client-side controls with the historical ids / classes). Because these controls are spread over several blocks and never submitted, they are rendered with `form_widget` / `form_label` only.

Overrides and demos must keep using these Form views; do not reintroduce raw form controls.

## Translations (REQ-I18N)

Domain: **`NowoApiStudioBundle`**

The bundle ships catalogues for **`de`**, **`en`**, **`es`**, **`fr`**, **`it`**, **`nl`**, and **`pt`** under `src/Resources/translations/`.

### Override in the application

```yaml
# translations/NowoApiStudioBundle.es.yaml
workspace:
    title: Mis espacios de trabajo
```

Symfony uses application translations first; missing keys fall back to the bundle.

UI/documentation locales are configured via `nowo_api_studio.ui.locales` (see [CONFIGURATION.md](CONFIGURATION.md)).

## Browser console

The bundle's script logs one line when it loads (`📦 [api-studio/<script>] script loaded, build: 2026-11-23 14:05 UTC`) so a developer can tell which build a page runs. To silence it, set `<html data-nowo-console="quiet">` or `globalThis.NOWO_CONSOLE = 'quiet'` before the script loads; nothing is printed then. The default is unchanged.
