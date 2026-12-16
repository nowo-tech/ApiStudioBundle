<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Twig;

use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Security\FolderAccess;
use Nowo\ApiStudioBundle\Service\LocaleManager;
use Nowo\ApiStudioBundle\Service\StudioNavigationProvider;
use Nowo\ApiStudioBundle\Service\VariableSyntax;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFunction;

use function array_pop;
use function is_array;

/**
 * Exposes API Studio UI globals and helpers to Twig templates.
 */
final class ApiStudioExtension extends AbstractExtension implements GlobalsInterface
{
    /** `ui.layout_template` (null = the UiKit admin layout); kept for host templates, the pages use page.layout. */
    public const GLOBAL_LAYOUT_TEMPLATE = 'nowo_api_studio_layout_template';

    /** Deprecated `ui.css_framework` (null when not set); the CSS stack is nowo_ui_kit.css_framework. */
    public const GLOBAL_CSS_FRAMEWORK = 'nowo_api_studio_css_framework';

    /** `nowo_api_studio.scripts.mode`: pre/post scripts run in the page (1.10 behaviour, needs 'unsafe-eval'). */
    public const SCRIPTS_INLINE = 'inline';

    /** Scripts are neither rendered nor run (stored scripts are kept). */
    public const SCRIPTS_DISABLED = 'disabled';

    /** 1.15: scripts run in an opaque-origin sandboxed frame with its own CSP (no `'unsafe-eval'` on the page). */
    public const SCRIPTS_SANDBOX = 'sandbox';

    public const SCRIPTS_MODES = [self::SCRIPTS_INLINE, self::SCRIPTS_SANDBOX, self::SCRIPTS_DISABLED];

    /** 1.29 `ui.tree_filter`: the tree's filter field only while the tree lists at least one endpoint (default). */
    public const TREE_FILTER_AUTO = 'auto';

    /** 1.29 `ui.tree_filter`: the tree's filter field on every page with the tree (1.28 behaviour). */
    public const TREE_FILTER_ALWAYS = 'always';

    public function __construct(
        private readonly LocaleManager $localeManager,
        private readonly StudioNavigationProvider $navigationProvider,
        private readonly ?string $layoutTemplate = null,
        private readonly ?string $cssFramework = null,
        private readonly string $scriptsMode = self::SCRIPTS_INLINE,
        private readonly ?ApiStudioAuthorization $authorization = null,
        private readonly bool $scriptsConfirmStored = true,
        private readonly bool $foldersEnabled = false,
        private readonly ?FolderAccess $folderAccess = null,
        private readonly int $scriptsTimeoutMs = 2000,
        private readonly int $scriptsSendBudget = 10,
        /** 1.29 `ui.tree_filter`: {@see self::TREE_FILTER_AUTO} or {@see self::TREE_FILTER_ALWAYS}. */
        private readonly string $treeFilter = self::TREE_FILTER_AUTO,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('api_studio_method_class', [$this, 'methodClass']),
            new TwigFunction('api_studio_var', [$this, 'formatVariable']),
            new TwigFunction('api_studio_nav_tree', [$this, 'navigationTree']),
            new TwigFunction('api_studio_tree_filter_shown', [$this, 'treeFilterShown']),
            new TwigFunction('nowo_api_studio_scripts_enabled', [$this, 'scriptsEnabled']),
            new TwigFunction('nowo_api_studio_scripts_confirm_stored', [$this, 'scriptsConfirmStored']),
            new TwigFunction('nowo_api_studio_scripts_mode', [$this, 'scriptsMode']),
            new TwigFunction('nowo_api_studio_scripts_timeout_ms', [$this, 'scriptsTimeoutMs']),
            new TwigFunction('nowo_api_studio_scripts_send_budget', [$this, 'scriptsSendBudget']),
            new TwigFunction('nowo_api_studio_can', [$this, 'can']),
            new TwigFunction('nowo_api_studio_folders_enabled', [$this, 'foldersEnabled']),
            new TwigFunction('nowo_api_studio_visible_endpoints', [$this, 'visibleEndpoints']),
        ];
    }

    /** @return array<string, mixed> */
    public function getGlobals(): array
    {
        return [
            'nowo_api_studio_locales'    => $this->localeManager->getEnabledLocales(),
            self::GLOBAL_LAYOUT_TEMPLATE => $this->layoutTemplate,
            self::GLOBAL_CSS_FRAMEWORK   => $this->cssFramework,
        ];
    }

    /**
     * Built at call time: Twig keeps globals for the whole Environment lifetime (the worker, when nothing resets it).
     *
     * @return list<array<string, mixed>>
     */
    public function navigationTree(): array
    {
        return $this->navigationProvider->buildTree();
    }

    /**
     * Whether the API tree renders its filter field (1.29, `ui.tree_filter`): always with `always`; with `auto` only
     * when `$tree` (the {@see navigationTree()} of the page) lists at least one endpoint, at the service root or in a
     * folder at any depth. Stateless: decided from the given tree only.
     *
     * @param array<mixed> $tree
     */
    public function treeFilterShown(array $tree): bool
    {
        if ($this->treeFilter === self::TREE_FILTER_ALWAYS) {
            return true;
        }

        $pending = [];
        foreach ($tree as $workspace) {
            foreach (is_array($workspace) && is_array($workspace['services'] ?? null) ? $workspace['services'] : [] as $service) {
                $pending[] = $service;
            }
        }
        // Services and folders share the shape {endpoints, folders}; walked with a stack (no recursion).
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!is_array($node)) {
                continue;
            }
            if (is_array($node['endpoints'] ?? null) && $node['endpoints'] !== []) {
                return true;
            }
            foreach (is_array($node['folders'] ?? null) ? $node['folders'] : [] as $folder) {
                $pending[] = $folder;
            }
        }

        return false;
    }

    /**
     * False with `scripts.mode: disabled`: the console renders no script tab and sends no script code to the browser.
     */
    public function scriptsEnabled(): bool
    {
        return $this->scriptsMode !== self::SCRIPTS_DISABLED;
    }

    /**
     * `scripts.confirm_stored` (1.13.2): the console asks before it runs stored service / endpoint scripts the browser
     * session has not approved. Only in `inline` mode: disabled runs nothing, and sandboxed scripts cannot reach the page.
     */
    public function scriptsConfirmStored(): bool
    {
        return $this->scriptsMode === self::SCRIPTS_INLINE && $this->scriptsConfirmStored;
    }

    /**
     * `scripts.mode` (1.15): `inline`, `sandbox` or `disabled`.
     */
    public function scriptsMode(): string
    {
        return $this->scriptsMode;
    }

    /**
     * `scripts.limits.time_ms` (1.15): wall time of one sandboxed phase before the frame is torn down.
     */
    public function scriptsTimeoutMs(): int
    {
        return $this->scriptsTimeoutMs;
    }

    /**
     * `scripts.limits.send_requests` (1.15): pm.sendRequest calls allowed per sandboxed phase.
     */
    public function scriptsSendBudget(): int
    {
        return $this->scriptsSendBudget;
    }

    /**
     * `nowo_api_studio.folders.enabled` (1.14): templates render folders, their links and the drag & drop markup.
     */
    public function foldersEnabled(): bool
    {
        return $this->foldersEnabled;
    }

    /**
     * The endpoints the user may see (1.14: a host folder checker may hide folders; without one, all of them).
     *
     * @param iterable<ApiEndpoint> $endpoints
     *
     * @return list<ApiEndpoint>
     */
    public function visibleEndpoints(iterable $endpoints): array
    {
        $visible = [];
        foreach ($endpoints as $endpoint) {
            if (!$this->folderAccess instanceof FolderAccess || $this->folderAccess->canEndpoint(ApiStudioAction::WorkspaceView, $endpoint)) {
                $visible[] = $endpoint;
            }
        }

        return $visible;
    }

    /**
     * Whether the current user may do $action (an {@see ApiStudioAction} value such as `workspace.edit`) on $workspace:
     * templates hide what is not granted. Unknown actions are false.
     */
    public function can(string $action, ?ApiWorkspace $workspace = null): bool
    {
        $case = ApiStudioAction::tryFrom($action);
        if (!$case instanceof ApiStudioAction) {
            return false;
        }

        return !$this->authorization instanceof ApiStudioAuthorization || $this->authorization->can($case, $workspace);
    }

    public function methodClass(string $method): string
    {
        return match (strtoupper($method)) {
            'GET'    => 'as-method-get',
            'POST'   => 'as-method-post',
            'PUT'    => 'as-method-put',
            'PATCH'  => 'as-method-patch',
            'DELETE' => 'as-method-delete',
            'SOAP'   => 'as-method-soap',
            default  => 'as-method-default',
        };
    }

    public function formatVariable(string $key): string
    {
        return VariableSyntax::formatKey($key);
    }
}
