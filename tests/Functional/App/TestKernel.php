<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\ApiStudioBundle\ApiStudioBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

/**
 * Minimal application kernel used to render the Api Studio pages in functional tests (SQLite, strict Twig).
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new DoctrineBundle();
        yield new SecurityBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new ApiStudioBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo_api_studio_functional/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo_api_studio_functional/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'router'                => ['utf8' => true],
            'csrf_protection'       => true,
            'form'                  => ['enabled' => true],
            'translator'            => ['default_path' => '%kernel.project_dir%/translations', 'fallbacks' => ['en']],
            'validation'            => ['enabled' => true],
            'php_errors'            => ['log' => false],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///' . sys_get_temp_dir() . '/nowo_api_studio_functional/' . $this->environment . '.sqlite'],
            'orm'  => ['auto_mapping' => true],
        ]);
        $container->extension('security', [
            'firewalls' => ['main' => ['lazy' => true, 'security' => false]],
        ]);
        $container->extension('nowo_ui_kit', ['css_framework' => 'custom', 'icon_set' => 'bootstrap-icons']);
        $container->extension('nowo_api_studio', [
            'enabled' => true,
            'ui'      => [
                'path'           => '/api-studio',
                'default_locale' => 'en',
                'locales'        => ['es', 'en'],
                'required_roles' => [],
                // One row per page so the pagination of the workspace list is exercised (REQ-PERF-001).
                'list_page_size' => 1,
            ],
            'security' => ['access_roles' => [], 'allow_unauthenticated' => true],
        ]);

        // Environment "folders" (1.14): folders on (max depth 3) with a host folder checker (TestFolderChecker).
        if (str_starts_with($this->environment, 'folders')) {
            $container->extension('nowo_api_studio', [
                'folders'  => ['enabled' => true, 'max_depth' => 3],
                'security' => ['folder_permission_checker' => TestFolderChecker::class],
            ]);
            $container->services()->set(TestFolderChecker::class)->public();
        }

        // Environment "folders_sandbox" (1.15): folders plus scripts.mode sandbox (workspace / folder scripts, frame).
        if ($this->environment === 'folders_sandbox') {
            $container->extension('nowo_api_studio', ['scripts' => ['mode' => 'sandbox']]);
        }

        // Environments "runner*" (1.27.0): assertions and collection runs on, small limits, outbound HTTP mocked
        // (RunnerHttpResponses); "runner_folders" adds folders with the host folder checker.
        if (str_starts_with($this->environment, 'runner')) {
            $container->extension('nowo_api_studio', [
                'runner' => ['enabled' => true, 'max_requests_per_run' => 6, 'max_iterations' => 3, 'max_assertions_per_endpoint' => 3, 'retention_days' => 30],
            ]);
            $container->services()->set('http_client', MockHttpClient::class)->factory([RunnerHttpResponses::class, 'client'])->public();
        }
        // Environment "runner_limits" (1.27.1, audit ZIC-3): one running run per actor and a 1-second run deadline.
        if ($this->environment === 'runner_limits') {
            $container->extension('nowo_api_studio', [
                'runner' => ['max_concurrent_runs' => 1, 'max_run_seconds' => 1],
            ]);
        }
        if ($this->environment === 'runner_folders') {
            $container->extension('nowo_api_studio', [
                // The smallest purge batch (10 rows): the run purge's batching is exercised with a few rows.
                'history'  => ['purge_batch_size' => 10],
                'folders'  => ['enabled' => true, 'max_depth' => 3],
                'security' => ['folder_permission_checker' => TestFolderChecker::class],
            ]);
            $container->services()->set(TestFolderChecker::class)->public();
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@ApiStudioBundle/Resources/config/routes.yaml');
    }
}
