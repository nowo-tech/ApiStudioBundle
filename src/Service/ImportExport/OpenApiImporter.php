<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service\ImportExport;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\ApiProtocol;
use Nowo\ApiStudioBundle\Enum\HttpMethod;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Model\ImportResult;
use Nowo\ApiStudioBundle\Repository\ApiFolderRepository;
use Nowo\ApiStudioBundle\Security\FolderAccess;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;

use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function mb_substr;
use function preg_replace;
use function trim;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Imports OpenAPI 3.x and Swagger 2.0 documents into services/endpoints.
 */
final class OpenApiImporter
{
    /** OpenAPI extension carrying an operation's folder path (1.14), top-level folder first. */
    public const FOLDER_EXTENSION = 'x-api-studio-folder';

    /** 1.29: longest name of a workspace created from a document (the column holds 128 characters). */
    public const WORKSPACE_NAME_MAX = 128;

    /** 1.29: name of a workspace created from a document without a usable `info.title`. */
    public const WORKSPACE_NAME_FALLBACK = 'Imported API';

    public function __construct(
        private readonly DocumentParser $parser,
        private readonly EntityManagerInterface $entityManager,
        private readonly bool $foldersEnabled = false,
        private readonly int $maxDepth = 8,
        private readonly ?ApiFolderRepository $folderRepository = null,
        private readonly ?FolderAccess $folderAccess = null,
        /** 1.26.0 (AS-LIMITS-1): ApiServiceCreateCheckEvent before an import creates its service; null = no check. */
        private readonly ?ApiStudioLimitGuard $limits = null,
    ) {
    }

    /**
     * @throws ApiStudioLimitDeniedException when the import would create a service and ApiServiceCreateCheckEvent
     *                                       refuses it (1.26.0); nothing was changed
     */
    public function import(
        ApiWorkspace $workspace,
        string $content,
        ?string $filename = null,
        ?ApiService $targetService = null,
    ): ImportResult {
        return $this->importDocument($workspace, $this->parse($content, $filename), $targetService);
    }

    /**
     * Parses and checks an OpenAPI 3.x / Swagger 2.0 document (1.29): the same parser, node budget and root-key check
     * as {@see import()}, without writing anything.
     *
     * @throws InvalidArgumentException when the document is not valid JSON / YAML, exceeds the node budget or has no
     *                                  `openapi` / `swagger` root key
     *
     * @return array<string, mixed>
     */
    public function parse(string $content, ?string $filename = null): array
    {
        $data = $this->parser->parse($content, $filename);
        if (!isset($data['swagger']) && !isset($data['openapi'])) {
            throw new InvalidArgumentException('Unsupported document: expected openapi or swagger root key.');
        }

        return $data;
    }

    /**
     * Imports a document {@see parse()} returned (1.29); {@see import()} parses and calls it.
     *
     * @param array<string, mixed> $data
     *
     * @throws ApiStudioLimitDeniedException when the import would create a service and ApiServiceCreateCheckEvent
     *                                       refuses it; nothing was changed
     */
    public function importDocument(ApiWorkspace $workspace, array $data, ?ApiService $targetService = null): ImportResult
    {
        // 1.26.0: a document becomes one new service unless it is imported into an existing one; asked before anything
        // of it is built or persisted.
        if (!$targetService instanceof ApiService) {
            $this->limits?->checkServiceCreate($workspace, 1, ApiServiceCreateCheckEvent::SOURCE_IMPORT_OPENAPI, $this->entityManager);
        }

        return isset($data['swagger'])
            ? $this->importSwagger2($workspace, $data, $targetService)
            : $this->importOpenApi3($workspace, $data, $targetService);
    }

    /**
     * The name of a workspace created from `$data` (1.29, import without a workspace): the document's `info.title`
     * with control and format characters as spaces, whitespace collapsed, trimmed and cut to
     * {@see self::WORKSPACE_NAME_MAX} characters; {@see self::WORKSPACE_NAME_FALLBACK} when that leaves nothing (no
     * title, not a string, invalid UTF-8).
     *
     * @param array<string, mixed> $data
     */
    public static function workspaceName(array $data): string
    {
        $info  = $data['info'] ?? null;
        $title = is_array($info) ? ($info['title'] ?? null) : null;
        if (!is_string($title)) {
            return self::WORKSPACE_NAME_FALLBACK;
        }

        $name = preg_replace(['/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '/\s+/u'], ' ', $title);
        $name = is_string($name) ? trim(mb_substr(trim($name), 0, self::WORKSPACE_NAME_MAX)) : '';

        return $name !== '' ? $name : self::WORKSPACE_NAME_FALLBACK;
    }

    /** @param array<string, mixed> $data */
    private function importOpenApi3(ApiWorkspace $workspace, array $data, ?ApiService $targetService): ImportResult
    {
        $info    = $data['info'] ?? [];
        $service = $targetService ?? $this->createService(
            $workspace,
            (string) ($info['title'] ?? 'Imported API'),
            $this->resolveOpenApi3BaseUrl($data),
        );

        $endpointsCreated = 0;
        $folders          = $this->foldersEnabled ? new FolderImportHelper($service, $this->entityManager, $this->folderRepository, $this->maxDepth, $this->folderAccess) : null;
        $tags             = self::tagDescriptions($data);
        foreach ($data['paths'] ?? [] as $path => $operations) {
            if (!is_string($path) || !is_array($operations)) {
                continue;
            }

            foreach ($operations as $method => $operation) {
                if (!is_array($operation) || !$this->isHttpMethod((string) $method)) {
                    continue;
                }

                $endpoint = $this->createEndpoint($service, (string) $method, $path, $operation);
                if ($folders instanceof FolderImportHelper) {
                    $endpoint->setFolder($this->folderFor($folders, $operation, $tags));
                    $endpoint->setSortOrder($endpointsCreated * 10);
                }
                $this->entityManager->persist($endpoint);
                ++$endpointsCreated;
            }
        }

        if (!$targetService instanceof ApiService) {
            $this->entityManager->persist($service);
        }

        return new ImportResult(
            servicesCreated: $targetService instanceof ApiService ? 0 : 1,
            endpointsCreated: $endpointsCreated,
            messages: ['Imported OpenAPI ' . ($data['openapi'] ?? '3.x')],
        );
    }

    /** @param array<string, mixed> $data */
    private function importSwagger2(ApiWorkspace $workspace, array $data, ?ApiService $targetService): ImportResult
    {
        $info     = $data['info'] ?? [];
        $basePath = (string) ($data['basePath'] ?? '');
        $host     = (string) ($data['host'] ?? '');
        $schemes  = $data['schemes'][0] ?? 'https';
        $baseUrl  = $host !== '' ? $schemes . '://' . $host . $basePath : '{{base_url}}';

        $service = $targetService ?? $this->createService(
            $workspace,
            (string) ($info['title'] ?? 'Imported Swagger API'),
            $baseUrl,
        );

        $endpointsCreated = 0;
        $folders          = $this->foldersEnabled ? new FolderImportHelper($service, $this->entityManager, $this->folderRepository, $this->maxDepth, $this->folderAccess) : null;
        $tags             = self::tagDescriptions($data);
        foreach ($data['paths'] ?? [] as $path => $operations) {
            if (!is_string($path) || !is_array($operations)) {
                continue;
            }

            foreach ($operations as $method => $operation) {
                if (!is_array($operation) || !$this->isHttpMethod((string) $method)) {
                    continue;
                }

                $endpoint = $this->createEndpoint($service, (string) $method, $path, $operation);
                if ($folders instanceof FolderImportHelper) {
                    $endpoint->setFolder($this->folderFor($folders, $operation, $tags));
                    $endpoint->setSortOrder($endpointsCreated * 10);
                }
                $this->entityManager->persist($endpoint);
                ++$endpointsCreated;
            }
        }

        if (!$targetService instanceof ApiService) {
            $this->entityManager->persist($service);
        }

        return new ImportResult(
            servicesCreated: $targetService instanceof ApiService ? 0 : 1,
            endpointsCreated: $endpointsCreated,
            messages: ['Imported Swagger ' . ($data['swagger'] ?? '2.0')],
        );
    }

    /**
     * 1.14: the operation's folder: its `x-api-studio-folder` path when it has one, else its first tag (a top-level
     * folder, with the tag's description), else the service root.
     *
     * @param array<string, mixed> $operation
     * @param array<string, string> $tags tag name => description
     */
    private function folderFor(FolderImportHelper $folders, array $operation, array $tags): ?ApiFolder
    {
        $path = $operation[self::FOLDER_EXTENSION] ?? null;
        if (is_array($path)) {
            $names = array_values(array_filter(array_map(static fn (mixed $name): string => is_scalar($name) ? trim((string) $name) : '', $path), static fn (string $name): bool => $name !== ''));
            if ($names !== []) {
                return $folders->path($names);
            }
        }

        $tag = $operation['tags'][0] ?? null;
        if (is_string($tag) && trim($tag) !== '') {
            return $folders->child(null, $tag, $tags[$tag] ?? null);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private static function tagDescriptions(array $data): array
    {
        $descriptions = [];
        foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $tag) {
            if (is_array($tag) && is_string($tag['name'] ?? null) && is_string($tag['description'] ?? null)) {
                $descriptions[$tag['name']] = $tag['description'];
            }
        }

        return $descriptions;
    }

    /** @param array<string, mixed> $operation */
    private function createEndpoint(ApiService $service, string $method, string $path, array $operation): ApiEndpoint
    {
        $name          = FolderImportHelper::cleanName($operation['summary'] ?? $operation['operationId'] ?? null, mb_substr(strtoupper($method) . ' ' . $path, 0, 128));
        $existingSlugs = array_map(static fn (ApiEndpoint $e): string => $e->getSlug(), $service->getEndpoints()->toArray());
        $slug          = SlugHelper::unique($name, $existingSlugs);

        $endpoint = new ApiEndpoint($name, $slug);
        $endpoint->setMethod(HttpMethod::from(strtoupper($method)));
        $endpoint->setPath($path);

        $queryParams = [];
        $headers     = [];
        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }

            $in        = (string) ($parameter['in'] ?? 'query');
            $paramName = (string) ($parameter['name'] ?? '');
            if ($paramName === '') {
                continue;
            }

            $example = $parameter['example'] ?? ($parameter['schema']['example'] ?? '');
            $value   = is_scalar($example) ? (string) $example : '';

            if ($in === 'header') {
                $headers[$paramName] = $value;
            } else {
                $queryParams[$paramName] = $value;
            }
        }

        $endpoint->setQueryParams($queryParams);
        $endpoint->setHeaders($headers);

        $body = $this->extractRequestBody($operation);
        if ($body !== null) {
            $endpoint->setRequestBodyTemplate($body);
        }

        $service->addEndpoint($endpoint);

        return $endpoint;
    }

    /** @param array<string, mixed> $operation */
    private function extractRequestBody(array $operation): ?string
    {
        if (isset($operation['requestBody']) && is_array($operation['requestBody'])) {
            foreach ($operation['requestBody']['content'] ?? [] as $content) {
                if (!is_array($content)) {
                    continue;
                }
                if (isset($content['example'])) {
                    return $this->stringifyExample($content['example']);
                }
            }
        }

        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (!is_array($parameter) || ($parameter['in'] ?? '') !== 'body') {
                continue;
            }
            if (isset($parameter['schema']['example'])) {
                return $this->stringifyExample($parameter['schema']['example']);
            }
        }

        return null;
    }

    private function stringifyExample(mixed $example): string
    {
        if (is_string($example)) {
            return $example;
        }

        return json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    /** @param array<string, mixed> $data */
    private function resolveOpenApi3BaseUrl(array $data): string
    {
        $server = $data['servers'][0]['url'] ?? null;
        if (is_string($server) && $server !== '') {
            return $server;
        }

        return '{{base_url}}';
    }

    private function createService(ApiWorkspace $workspace, string $name, string $baseUrl): ApiService
    {
        $existing = array_map(static fn (ApiService $s): string => $s->getSlug(), $workspace->getServices()->toArray());
        $service  = new ApiService($name, SlugHelper::unique($name, $existing));
        $service->setProtocol(ApiProtocol::Rest);
        $service->setBaseUrl($baseUrl);
        $workspace->addService($service);

        return $service;
    }

    private function isHttpMethod(string $method): bool
    {
        return in_array(strtoupper($method), HttpMethod::values(), true);
    }
}
