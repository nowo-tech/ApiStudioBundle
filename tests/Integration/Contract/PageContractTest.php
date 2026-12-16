<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Integration\Contract;

use Nowo\ApiStudioBundle\Tests\Support\ApiStudioPageFixtures;
use Nowo\ApiStudioBundle\Twig\ApiStudioExtension;
use Nowo\ApiStudioBundle\Twig\ApiStudioFormsExtension;
use Nowo\FormKitBundle\Twig\LocaleTabsTwigExtension;
use Nowo\UiKitBundle\Test\ContractStubExtension;
use Nowo\UiKitBundle\Test\PageContractTestCase;
use Nowo\UiKitBundle\Test\PageFixture;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\TwigFunction;

use function dirname;

/**
 * REQ-UI-003 page contract: every Api Studio page extends a UiKit scaffold (dashboard, list, show, form); no <html>,
 * CDN, inline handler or confirm(); framework classes only through theme slots; the stub theme is reflected; no raw or
 * missing translation keys (strict rule); the CSRF forms of the delete actions keep their hidden fields. Plus the Api
 * Studio regions: workbench tree, service dialogs, request console.
 */
final class PageContractTest extends PageContractTestCase
{
    private ?string $nonce = null;

    public static function pageFixtures(): iterable
    {
        $v = '@NowoApiStudioBundle/';

        yield 'dashboard' => new PageFixture($v . 'dashboard/index.html.twig', ApiStudioPageFixtures::dashboard());
        yield 'dashboard (empty)' => new PageFixture($v . 'dashboard/index.html.twig', ApiStudioPageFixtures::dashboard(true));
        yield 'workspaces' => new PageFixture($v . 'workspace/index.html.twig', ApiStudioPageFixtures::workspaceIndex());
        yield 'workspaces (empty)' => new PageFixture($v . 'workspace/index.html.twig', ApiStudioPageFixtures::workspaceIndex(true));
        yield 'workspace' => new PageFixture($v . 'workspace/show.html.twig', ApiStudioPageFixtures::workspaceShow());
        yield 'workspace edit' => new PageFixture($v . 'workspace/form.html.twig', ApiStudioPageFixtures::workspaceForm());
        yield 'workspace new' => new PageFixture($v . 'workspace/form.html.twig', ApiStudioPageFixtures::workspaceForm(false));
        yield 'services' => new PageFixture($v . 'service/index.html.twig', ApiStudioPageFixtures::serviceIndex());
        yield 'services (empty)' => new PageFixture($v . 'service/index.html.twig', ApiStudioPageFixtures::serviceIndex(true));
        yield 'service' => new PageFixture($v . 'service/show.html.twig', ApiStudioPageFixtures::serviceShow());
        yield 'service edit' => new PageFixture($v . 'service/form.html.twig', ApiStudioPageFixtures::serviceForm());
        yield 'service new' => new PageFixture($v . 'service/form.html.twig', ApiStudioPageFixtures::serviceForm(false));
        yield 'endpoints' => new PageFixture($v . 'endpoint/index.html.twig', ApiStudioPageFixtures::endpointIndex());
        yield 'endpoints (empty)' => new PageFixture($v . 'endpoint/index.html.twig', ApiStudioPageFixtures::endpointIndex(true));
        yield 'request console' => new PageFixture($v . 'endpoint/show.html.twig', ApiStudioPageFixtures::endpointShow());
        yield 'request console (no history)' => new PageFixture($v . 'endpoint/show.html.twig', ApiStudioPageFixtures::endpointShow(false));
        yield 'endpoint edit' => new PageFixture($v . 'endpoint/form.html.twig', ApiStudioPageFixtures::endpointForm());
        yield 'endpoint new' => new PageFixture($v . 'endpoint/form.html.twig', ApiStudioPageFixtures::endpointForm(false));
        yield 'environments' => new PageFixture($v . 'environment/index.html.twig', ApiStudioPageFixtures::environmentIndex());
        yield 'environments (empty)' => new PageFixture($v . 'environment/index.html.twig', ApiStudioPageFixtures::environmentIndex(true));
        yield 'environment' => new PageFixture($v . 'environment/show.html.twig', ApiStudioPageFixtures::environmentShow());
        yield 'environment (no variable)' => new PageFixture($v . 'environment/show.html.twig', ApiStudioPageFixtures::environmentShow(true));
        yield 'environment edit' => new PageFixture($v . 'environment/form.html.twig', ApiStudioPageFixtures::environmentForm());
        yield 'environment new' => new PageFixture($v . 'environment/form.html.twig', ApiStudioPageFixtures::environmentForm(false));
        yield 'import / export hub' => new PageFixture($v . 'import_export/hub.html.twig', ApiStudioPageFixtures::importExportHub());
        yield 'import (workspace)' => new PageFixture($v . 'import_export/import.html.twig', ApiStudioPageFixtures::import());
        yield 'import (service)' => new PageFixture($v . 'import_export/import.html.twig', ApiStudioPageFixtures::import('service'));
        yield 'import (environment)' => new PageFixture($v . 'import_export/import.html.twig', ApiStudioPageFixtures::import('environment'));
    }

    public function testHeaderModeKeepsTheCreateActionsAsToolbarButtons(): void
    {
        $page = ApiStudioPageFixtures::workspaceShow();

        self::assertSame('toolbar', $page['page']->header->actionsLayout);
        $html = $this->renderPage(new PageFixture('@NowoApiStudioBundle/workspace/show.html.twig', $page))->html;
        self::assertStringContainsString('data-testid="api-studio-new-service"', $html);
        self::assertStringNotContainsString('data-nowo-ui-header-more', $html);
    }

    public function testPageActionsModePutsEveryCreateActionInThePageActionsMenu(): void
    {
        $factory = ApiStudioPageFixtures::pageActionsFactory();
        $page    = ApiStudioPageFixtures::workspaceShow($factory);
        $header  = $page['page']->header;

        self::assertSame('split', $header->actionsLayout);
        foreach ($header->actions as $action) {
            self::assertNotSame('primary', $action->resolvedVariant());
        }

        $menu = $this->renderPage(new PageFixture('@NowoUiKitBundle/partials/_header_actions.html.twig', ['actions' => $header->actions, 'bundle' => 'NowoApiStudioBundle']))->html;
        self::assertStringContainsString('data-nowo-ui-header-more', $menu, 'The entries are in the page-actions menu.');
        self::assertStringContainsString('data-testid="api-studio-new-service"', $menu);

        $html = $this->renderPage(new PageFixture('@NowoApiStudioBundle/workspace/show.html.twig', $page))->html;
        self::assertStringContainsString('data-testid="api-studio-new-service"', $html);

        $list = ApiStudioPageFixtures::workspaceIndex(false, $factory);
        self::assertSame('split', $list['page']->header->actionsLayout);
        self::assertStringContainsString('data-testid="api-studio-new-workspace"', $this->renderPage(new PageFixture('@NowoApiStudioBundle/workspace/index.html.twig', $list))->html);
    }

    public function testWorkbenchTreeMarksTheOpenBranch(): void
    {
        $html = $this->renderPage(new PageFixture('@NowoApiStudioBundle/endpoint/show.html.twig', ApiStudioPageFixtures::endpointShow()))->html;

        self::assertStringContainsString('data-testid="api-studio-workbench"', $html);
        self::assertMatchesRegularExpression('#class="as-tree-group is-open" data-tree-group>\s*<div class="as-tree-label is-active"#', $html);
        self::assertStringContainsString('class="as-tree-svc is-active"', $html);
        self::assertStringContainsString('id="as-tree-filter"', $html);
    }

    public function testWorkbenchSpansTheWholeHostSlot(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../../src/Resources/public/api-studio-theme.css');

        // Hosts style the cards / show-sections regions as grids: the workbench must take every column, never one cell.
        self::assertMatchesRegularExpression('#\.as-workbench\s*\{[^}]*grid-column:\s*1\s*/\s*-1#', $css);

        foreach (['dashboard/index.html.twig' => ApiStudioPageFixtures::dashboard(), 'endpoint/show.html.twig' => ApiStudioPageFixtures::endpointShow()] as $tpl => $fixture) {
            $html = $this->renderPage(new PageFixture('@NowoApiStudioBundle/' . $tpl, $fixture))->html;
            self::assertStringContainsString('class="as-app as-workbench" data-testid="api-studio-workbench"', $html, $tpl);
        }
    }

    public function testServiceDialogsLoadOnOpenFromTheKebab(): void
    {
        $html = $this->renderPage(new PageFixture('@NowoApiStudioBundle/workspace/show.html.twig', ApiStudioPageFixtures::workspaceShow()))->html;

        self::assertMatchesRegularExpression('#<dialog id="as-service-dialog"[^>]*data-nowo-ui-remote-form#', $html);
        foreach (['as-service-export-modal', 'as-service-import-modal', 'as-service-delete-modal'] as $id) {
            self::assertStringNotContainsString('id="' . $id . '"', $html);
        }
        self::assertStringContainsString('data-nowo-ui-kebab', $html);
        self::assertStringContainsString('data-nowo-ui-dialog-open="as-service-dialog"', $html);
        self::assertStringNotContainsString('data-delete-token', $html);
        self::assertStringNotContainsString('as-modal-backdrop', $html);
    }

    public function testDeletesGoThroughTheConfirmContract(): void
    {
        $workspace = $this->renderPage(new PageFixture('@NowoApiStudioBundle/workspace/form.html.twig', ApiStudioPageFixtures::workspaceForm()))->html;
        $service   = $this->renderPage(new PageFixture('@NowoApiStudioBundle/service/form.html.twig', ApiStudioPageFixtures::serviceForm()))->html;

        self::assertStringContainsString('data-nowo-ui-confirm', $workspace);
        self::assertStringContainsString('data-testid="api-studio-workspace-delete"', $workspace);
        self::assertStringContainsString('data-nowo-confirm-expected="Users API"', $service);
        self::assertMatchesRegularExpression('#name="confirmation"[^>]*value="Users API"|value="Users API"[^>]*name="confirmation"#', $service);
    }

    public function testRequestConsoleUsesDialogsAndCarriesTheCspNonce(): void
    {
        $page = new PageFixture('@NowoApiStudioBundle/endpoint/show.html.twig', ApiStudioPageFixtures::endpointShow());
        $html = $this->renderPage($page)->html;

        self::assertMatchesRegularExpression('#<dialog id="tester-example-modal"[^>]*data-nowo-ui-dialog#', $html);
        self::assertMatchesRegularExpression('#<dialog id="tester-example-delete-modal"[^>]*data-nowo-ui-dialog#', $html);
        self::assertStringContainsString('<script src="/assets/api-tester.js" defer></script>', $html);
        self::assertStringContainsString('data-testid="api-studio-history"', $html);

        $this->nonce = 'n0nce';
        self::assertStringContainsString('<script src="/assets/api-tester.js" defer nonce="n0nce"></script>', $this->renderPage($page)->html);
    }

    protected static function templatePaths(): array
    {
        return ['NowoApiStudioBundle' => dirname(__DIR__, 3) . '/src/Resources/views'] + self::formKitViews();
    }

    protected static function translationDirs(): array
    {
        return [dirname(__DIR__, 3) . '/src/Resources/translations'];
    }

    protected static function templatesDocument(): string
    {
        return dirname(__DIR__, 3) . '/docs/TEMPLATES.md';
    }

    protected static function strictMissingTranslations(): bool
    {
        return true;
    }

    protected static function formThemes(): array
    {
        return ['form_div_layout.html.twig'];
    }

    protected function configureTwig(Environment $twig): void
    {
        $twig->addExtension(new ApiStudioFormsExtension(ApiStudioPageFixtures::formFactory()));
        $twig->addExtension(new LocaleTabsTwigExtension(['es', 'en'], 'en', true));
        $twig->addFunction(new TwigFunction('api_studio_nav_tree', ApiStudioPageFixtures::navigationTree(...)));
        // 1.29 `ui.tree_filter: auto`: the fixture tree lists endpoints.
        $twig->addFunction(new TwigFunction('api_studio_tree_filter_shown', static fn (array $tree): bool => $tree !== []));
        $twig->addFunction(new TwigFunction('api_studio_method_class', static fn (string $method): string => 'as-method-' . strtolower($method)));
        $twig->addFunction(new TwigFunction('api_studio_var', static fn (string $key): string => '{{' . $key . '}}'));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scripts_enabled', static fn (): bool => true));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scripts_confirm_stored', static fn (): bool => true));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scripts_mode', static fn (): string => 'inline'));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scripts_timeout_ms', static fn (): int => 2000));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scripts_send_budget', static fn (): int => 10));
        $twig->addFunction(new TwigFunction('nowo_api_studio_can', static fn (): bool => true));
        $twig->addFunction(new TwigFunction('nowo_api_studio_folders_enabled', static fn (): bool => true));
        // 1.17: the scope-aware path() of the bundle templates (the stub path() of the contract kit).
        $twig->addFunction(new TwigFunction('api_studio_path', static fn (string $name, array $parameters = []): string => ContractStubExtension::path($name, $parameters)));
        $twig->addFunction(new TwigFunction('nowo_api_studio_scope', static fn (): null => null));
        $twig->addFunction(new TwigFunction('nowo_api_studio_visible_endpoints', static fn (iterable $endpoints): array => [...$endpoints]));
        $twig->addGlobal('nowo_api_studio_locales', ['es', 'en']);
        $twig->addGlobal(ApiStudioExtension::GLOBAL_LAYOUT_TEMPLATE, null);
        $twig->addGlobal(ApiStudioExtension::GLOBAL_CSS_FRAMEWORK, null);

        if ($this->nonce !== null) {
            $request = Request::create('/');
            $request->attributes->set('csp_nonce', $this->nonce);
            $request->attributes->set('_route', 'nowo_ui_contract_page');
            $request->attributes->set('_route_params', []);
            $stack = new RequestStack();
            $stack->push($request);
            $twig->getGlobals()['app']->setRequestStack($stack);
        }
    }

    /**
     * FormKit views (the endpoint form renders its locale tabs partial).
     *
     * @return array<string, string>
     */
    private static function formKitViews(): array
    {
        return ['NowoFormKitBundle' => dirname(__DIR__, 3) . '/vendor/nowo-tech/form-kit-bundle/src/Resources/views'];
    }
}
