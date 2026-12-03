<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ApiStudioBundle\Repository\ApiRunResultRepository;

/**
 * One request of a collection run (1.27.0, spec 004 FR-TEST-003): the endpoint (id and name, kept after the endpoint
 * is deleted), the iteration, the outcome and the assertion results with masked excerpts (never a secret value: the
 * excerpts come from the masked response, like the history). Deleted with its run.
 */
#[ORM\Entity(repositoryClass: ApiRunResultRepository::class)]
#[ORM\Table(name: 'run_result')]
#[ORM\Index(name: 'idx_run_result_run', columns: ['run_id', 'seq_no'])]
class ApiRunResult
{
    /** Sent; transport fine and every assertion passed. */
    public const OUTCOME_PASSED = 'passed';

    /** Sent; a transport error or an assertion that did not pass. */
    public const OUTCOME_FAILED = 'failed';

    /** Not sent: refused by the host's run check (the run stopped here). */
    public const OUTCOME_DENIED = 'denied';

    /** Not sent: the folder checker does not let the run's user run this endpoint. */
    public const OUTCOME_SKIPPED = 'skipped';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null; // @phpstan-ignore property.unusedType (Doctrine UnitOfWork)

    #[ORM\ManyToOne(targetEntity: ApiRun::class)]
    #[ORM\JoinColumn(name: 'run_id', nullable: false, onDelete: 'CASCADE')]
    private ApiRun $run;

    #[ORM\Column(name: 'seq_no', type: Types::INTEGER)]
    private int $sequence;

    #[ORM\Column(type: Types::INTEGER)]
    private int $iteration;

    #[ORM\Column(name: 'endpoint_id', type: Types::INTEGER, nullable: true)]
    private ?int $endpointId;

    #[ORM\Column(name: 'endpoint_name', type: Types::STRING, length: 255)]
    private string $endpointName;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $method;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $outcome;

    #[ORM\Column(name: 'response_status', type: Types::INTEGER, nullable: true)]
    private ?int $responseStatus = null;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER, options: ['default' => 0])]
    private int $durationMs = 0;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: Types::JSON)]
    private array $assertions = [];

    /** Masked transport error, or why the request was not sent. */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $error = null;

    /** The request history row the request wrote (no foreign key: the history purge may remove it first). */
    #[ORM\Column(name: 'history_id', type: Types::INTEGER, nullable: true)]
    private ?int $historyId = null;

    /**
     * @param list<array<string, mixed>> $assertions
     */
    public function __construct(ApiRun $run, int $sequence, int $iteration, ?int $endpointId, string $endpointName, string $method, string $outcome, array $assertions = [])
    {
        $this->run          = $run;
        $this->sequence     = $sequence;
        $this->iteration    = $iteration;
        $this->endpointId   = $endpointId;
        $this->endpointName = mb_substr($endpointName, 0, 255);
        $this->method       = mb_substr($method, 0, 16);
        $this->outcome      = $outcome;
        $this->assertions   = $assertions;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRun(): ApiRun
    {
        return $this->run;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getIteration(): int
    {
        return $this->iteration;
    }

    public function getEndpointId(): ?int
    {
        return $this->endpointId;
    }

    public function getEndpointName(): string
    {
        return $this->endpointName;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getResponseStatus(): ?int
    {
        return $this->responseStatus;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAssertions(): array
    {
        return $this->assertions;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getHistoryId(): ?int
    {
        return $this->historyId;
    }

    /**
     * What the sent request answered.
     */
    public function setResponse(?int $status, int $durationMs, ?string $error, ?int $historyId): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->responseStatus = $status;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->durationMs = $durationMs;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->error = $error === null ? null : mb_substr($error, 0, 255);
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->historyId = $historyId;

        return $this;
    }
}
