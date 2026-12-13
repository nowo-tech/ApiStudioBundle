<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Repository\ApiRunRepository;

/**
 * A collection run of a service or a folder (1.27.0, spec 004 FR-TEST-003): who started it, from where, its counts
 * and its state; its results are {@see ApiRunResult} rows. Mapped only with `nowo_api_studio.runner.enabled` (the
 * table is `{prefix}run`); deleted with its workspace, by `nowo:api-studio:runs:purge` after
 * `runner.retention_days`; `started_by` is anonymised by the GDPR erasure. The folder and the environment are kept as
 * ids and names (no foreign key: a run report outlives them).
 */
#[ORM\Entity(repositoryClass: ApiRunRepository::class)]
#[ORM\Table(name: 'run')]
#[ORM\Index(name: 'idx_run_workspace', columns: ['workspace_id', 'started_at'])]
#[ORM\Index(name: 'idx_run_started_at', columns: ['started_at'])]
#[ORM\Index(name: 'idx_run_actor', columns: ['started_by', 'id'])]
class ApiRun
{
    /** Started from the studio pages. */
    public const SOURCE_UI = 'ui';

    /** Started by `nowo:api-studio:run`. */
    public const SOURCE_CLI = 'cli';

    /** Longest actor id stored (the history column holds the same). */
    public const MAX_ACTOR_LENGTH = 64;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null; // @phpstan-ignore property.unusedType (Doctrine UnitOfWork)

    #[ORM\ManyToOne(targetEntity: ApiWorkspace::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private ApiWorkspace $workspace;

    #[ORM\ManyToOne(targetEntity: ApiService::class)]
    #[ORM\JoinColumn(name: 'service_id', nullable: true, onDelete: 'SET NULL')]
    private ?ApiService $service = null;

    #[ORM\Column(name: 'folder_id', type: Types::INTEGER, nullable: true)]
    private ?int $folderId = null;

    /** The service name, and the folder path when a folder was run (`Service / Folder / Sub`). */
    #[ORM\Column(name: 'target_name', type: Types::STRING, length: 255)]
    private string $targetName;

    #[ORM\Column(name: 'environment_id', type: Types::INTEGER, nullable: true)]
    private ?int $environmentId = null;

    #[ORM\Column(name: 'environment_name', type: Types::STRING, length: 128, nullable: true)]
    private ?string $environmentName = null;

    #[ORM\Column(name: 'started_by', type: Types::STRING, length: self::MAX_ACTOR_LENGTH, nullable: true)]
    private ?string $startedBy = null;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $source;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: RunStatus::class)]
    private RunStatus $status = RunStatus::Running;

    #[ORM\Column(type: Types::INTEGER)]
    private int $iterations;

    /** Requests the run sent (or tried to send). */
    #[ORM\Column(name: 'request_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $requestCount = 0;

    /** Requests whose transport succeeded and whose assertions all passed. */
    #[ORM\Column(name: 'passed_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $passedCount = 0;

    /** Requests that failed (transport error or an assertion that did not pass). */
    #[ORM\Column(name: 'failed_count', type: Types::INTEGER, options: ['default' => 0])]
    private int $failedCount = 0;

    #[ORM\Column(name: 'assertions_passed', type: Types::INTEGER, options: ['default' => 0])]
    private int $assertionsPassed = 0;

    #[ORM\Column(name: 'assertions_failed', type: Types::INTEGER, options: ['default' => 0])]
    private int $assertionsFailed = 0;

    /**
     * The run check's reason when a request was refused (status `denied`; never shown on the pages), or since 1.28.0
     * why a `failed` run stopped early: `time_limit` (`runner.max_run_seconds`) or `aborted` (an exception).
     */
    #[ORM\Column(name: 'denied_code', type: Types::STRING, length: 64, nullable: true)]
    private ?string $deniedCode = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    public function __construct(ApiWorkspace $workspace, string $targetName, string $source, int $iterations)
    {
        $this->workspace  = $workspace;
        $this->targetName = mb_substr($targetName, 0, 255);
        $this->source     = $source;
        $this->iterations = $iterations;
        $this->startedAt  = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWorkspace(): ApiWorkspace
    {
        return $this->workspace;
    }

    public function getService(): ?ApiService
    {
        return $this->service;
    }

    public function setService(?ApiService $service): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->service = $service;

        return $this;
    }

    public function getFolderId(): ?int
    {
        return $this->folderId;
    }

    public function setFolderId(?int $folderId): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->folderId = $folderId;

        return $this;
    }

    public function getTargetName(): string
    {
        return $this->targetName;
    }

    public function getEnvironmentId(): ?int
    {
        return $this->environmentId;
    }

    public function getEnvironmentName(): ?string
    {
        return $this->environmentName;
    }

    public function setEnvironment(?int $id, ?string $name): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->environmentId = $id;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->environmentName = $name === null ? null : mb_substr($name, 0, 128);

        return $this;
    }

    public function getStartedBy(): ?string
    {
        return $this->startedBy;
    }

    public function setStartedBy(?string $startedBy): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->startedBy = $startedBy;

        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getStatus(): RunStatus
    {
        return $this->status;
    }

    public function getIterations(): int
    {
        return $this->iterations;
    }

    public function getRequestCount(): int
    {
        return $this->requestCount;
    }

    public function getPassedCount(): int
    {
        return $this->passedCount;
    }

    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    public function getAssertionsPassed(): int
    {
        return $this->assertionsPassed;
    }

    public function getAssertionsFailed(): int
    {
        return $this->assertionsFailed;
    }

    public function getDeniedCode(): ?string
    {
        return $this->deniedCode;
    }

    public function getStartedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * Records the final state and counts of the run.
     */
    public function finish(RunStatus $status, int $requests, int $passed, int $failed, int $assertionsPassed, int $assertionsFailed, ?string $deniedCode = null): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->status = $status;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->requestCount = $requests;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->passedCount = $passed;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->failedCount = $failed;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->assertionsPassed = $assertionsPassed;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->assertionsFailed = $assertionsFailed;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->deniedCode = $deniedCode;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->finishedAt = new DateTimeImmutable();
    }
}
