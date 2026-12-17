# API Studio Bundle

[![CI](https://github.com/nowo-tech/ApiStudioBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/ApiStudioBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/api-studio-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/api-studio-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/api-studio-bundle.svg)](https://packagist.org/packages/nowo-tech/api-studio-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/ApiStudioBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/ApiStudioBundle) [![Coverage](https://img.shields.io/badge/Coverage-99.53%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install from [Packagist](https://packagist.org/packages/nowo-tech/api-studio-bundle) and give the repo a star on GitHub.

Manage, document, and test REST, SOAP, and GraphQL APIs from a built-in dashboard — an API workbench that lives inside your Symfony application.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including worker mode with the kernel not reset between requests (`FRANKENPHP_RESET_KERNEL=false`, and hosts without the services resetter) — see [FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md).

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/workspace-services.webp" alt="API Studio workspace listing REST and SOAP services with their endpoints" />
      <br /><sub>Workspace catalogue — REST and SOAP services with their endpoints</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/request-console.webp" alt="API Studio request console after sending a POST that returned 201" />
      <br /><sub>Request console — live POST with the 201 response body</sub>
    </td>
  </tr>
</table>

## Features

- **Workspaces** — group services, environments, and endpoints
- **Services** — third-party or internal APIs (REST, SOAP, GraphQL)
- **Environments & variables** — `{{base_url}}`, tokens, secrets per environment
- **Endpoints** — method, path, headers, body templates, SOAP actions
- **Multilingual docs** — per-endpoint translations (title, description, notes)
- **Request/response examples** — document sample payloads
- **Request console** — execute and inspect live responses from the UI
- **History** — last executions persisted per endpoint; retention purge (default 90 days, cron or Messenger) and GDPR erasure / export (UserKit bridges or plain ports), see [USAGE](docs/USAGE.md#personal-data-and-retention-124)
- **Tenants and scopes** — workspaces per tenant (1.11) and per host sub-scope such as a project (1.17, a project tab mounted under the host prefix), plus an idempotent seed API with secret references only
- **Import / Export** — OpenAPI 3 & Swagger 2, Postman collections, environment variables (JSON/YAML/.env)
- **Browser scripts** — pre/post-request JavaScript in the console (`pm.environment.set`, `pm.response.json`, tests)
- **Test cases and collection runs** (1.27, `runner.enabled`) — declarative assertions per endpoint (status, header, body, JSONPath, XPath, JSON Schema, response time; bounded evaluation), runs of a service or folder from the studio or `php bin/console nowo:api-studio:run` with JSON / JUnit reports, optional concurrent-run and wall-clock limits, retention purge `nowo:api-studio:runs:purge`; see [USAGE](docs/USAGE.md#test-cases-and-collection-runs-1270)
- **Header search** — optional SearchKit groups for workspaces, services and endpoints, in org and project scope, showing only what the user may open (see [USAGE](docs/USAGE.md#global-search))

## Installation

```bash
composer require nowo-tech/api-studio-bundle
```

Register the bundle and hard dependencies (Flex usually does this):

```php
// config/bundles.php
Nowo\ApiStudioBundle\ApiStudioBundle::class => ['all' => true],
Nowo\UiKitBundle\NowoUiKitBundle::class => ['all' => true],
Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true],
Twig\Extra\TwigExtraBundle\TwigExtraBundle::class => ['all' => true],
```

Install the Asset component (required for Twig `asset()` in the request console):

```bash
composer require symfony/asset
```

Import routes:

```yaml
# config/routes.yaml
nowo_api_studio:
    resource: '@ApiStudioBundle/Resources/config/routes.yaml'
```

Configure:

```yaml
# config/packages/nowo_api_studio.yaml
nowo_api_studio:
    enabled: true
    ui:
        path: '/api-studio'
        locales: [en, es]
    security:
        access_roles: [ROLE_ADMIN]
```

Sync schema and optional demo data:

```bash
php bin/console nowo:api-studio:sync-schema
php bin/console nowo:api-studio:seed-demo
make assets
php bin/console assets:install
```

Open `/api-studio` in your browser.

## Requirements

- PHP >= 8.2 < 8.7
- Symfony 7.4+ or 8.x
- Doctrine ORM `^3.7`
- `ext-json`
- `ext-soap` (optional, for SOAP execution)
- [UiKitBundle](https://github.com/nowo-tech/UiKitBundle) `^1.4`
- [FormKitBundle](https://github.com/nowo-tech/FormKitBundle) `^2.0`
- `twig/extra-bundle` + `twig/string-extra` `^3.12` (REQ-TWIG-004)

## Browser scripts (pre/post-request)

Scripts run **in the browser** before and after each test request — ideal for chaining auth flows and updating environment variables without server-side code execution.

```javascript
// Pre-request — set timestamp or override token before send
pm.environment.set('timestamp', Date.now().toString());

// Post-request — extract token from response for next call
const data = pm.response.json();
if (data && data.data && data.data.token) {
  pm.environment.set('access_token', data.data.token);
}
pm.test('Status is 200', function () {
  pm.expect(pm.response.code).to.equal(200);
});
```

- **Tabs**: Pre-request / Post-request in the endpoint console (editable per session; save via endpoint edit form to persist)
- **Service scripts**: optional pre/post at service level (always run first/last)
- **Runtime variables**: stored in `sessionStorage` for the tab session; preview URL updates immediately
- **Persist**: checkbox **Persist variable changes** saves script-modified keys to the selected environment in the database

API available: `pm.environment.get/set`, `pm.variables`, `pm.request.body`, `pm.response.json()`, `pm.test()`, `pm.console.log()`.

## Import & Export

From any workspace (`/api-studio/workspaces/{id}` → **Import / Export**):

| Action | Formats |
|--------|---------|
| Import API spec | OpenAPI 3.x, Swagger 2.0 (`.json`, `.yaml`) |
| Import Postman | Collection v2.x (`.json`), optional collection variables |
| Import variables | JSON, YAML, `.env` (merge or replace) |
| Export OpenAPI | Workspace or single service → JSON |
| Export variables | Per environment or whole workspace → JSON, YAML, `.env` |

Service-level import adds endpoints to an existing service. Workspace-level import creates a new REST service.

## Frontend assets (TypeScript)

Browser scripts live in `src/Resources/assets/src/` and compile to `src/Resources/public/` with **pnpm** + Vite:

```bash
make assets          # pnpm install && pnpm run build (inside Docker)
pnpm run build       # compile only (host, if pnpm is installed)
pnpm run typecheck   # tsc --noEmit
```

Entry points: `api-tester`, `api-body-tools`, `api-script-runtime`, `api-studio-shell`, `api-endpoint-doc`.

## Demo

```bash
make -C demo up-symfony8
```

Default URL: http://localhost:8023 (override with `PORT`).

Playwright e2e: `make -C demo/symfony8 test-e2e`; refresh the README screenshots with `make -C demo/symfony8 demo-screenshots` (see [CONTRIBUTING](docs/CONTRIBUTING.md#end-to-end-tests-and-screenshots-req-demo-013)).

Optional FrankenPHP mode via `FRANKENPHP_MODE=worker|classic` in `demo/symfony8/.env` (see [demo/README.md](demo/README.md) and [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md)).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Concurrency (REQ-RUNTIME-003)](docs/CONCURRENCY.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [Demo FrankenPHP](docs/DEMO-FRANKENPHP.md)

## Tests and coverage

```bash
make test
make test-coverage
make test-with-db
make test-coverage-with-db
```

- PHP: **99.53%** lines (11381/11435) of the whole `src/` tree (`phpunit.xml.dist` excludes only `src/Resources`, CI job PHP 8.4 + Symfony 7.4 with SearchKit, CI run 49881047858 on `main` 03e8705, 2026-12-16; the 1.17 scope, seed and conflict code and the 1.27 assertion and runner code are at 100%). CI and `make test-coverage` fail below **99%** (`composer coverage-check`, `scripts/check-coverage.php`, REQ-TEST-003).
- Real databases: `make test-with-db` (and `make test-coverage-with-db` for the coverage text) / CI job *Databases* run the two-connection race suite (`tests/Database`) on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 ([CONCURRENCY](docs/CONCURRENCY.md)).
- UI: the page contract test (`tests/Integration/Contract/PageContractTest.php`) renders every page against the UiKit stub host for `none`, `bootstrap5` and `tailwind`.
- TS/JS: **96.15%** lines (1699/1767), 96.08% statements, 86.75% branches, 96.37% functions (Vitest + `@vitest/coverage-v8` over `src/Resources/assets/src/`, `pnpm run test:coverage`, CI run 49881047858, 2026-12-16). The `assets` CI job fails below 95% lines / statements / functions and 85% branches (`vitest.config.ts`; REQ-TEST-003 asks for >= 90% lines); the frame relay, lockdown, node refusal and require guard are held at 100% lines.
- Python: **N/A**

PHP coverage is reported in CI and via `make test-coverage` (see README badge and release-check).

## License

MIT — see [LICENSE](LICENSE).
