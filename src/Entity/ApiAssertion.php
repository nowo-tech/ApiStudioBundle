<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\ApiStudioBundle\Repository\ApiAssertionRepository;

/**
 * A declarative assertion of an endpoint (1.27.0, spec 004 FR-TEST-001): evaluated on the masked response after the
 * console's Send and by the collection runner. Mapped only with `nowo_api_studio.runner.enabled` (the table is
 * `{prefix}assertion`); deleted with its endpoint. The edit form is guarded by the row version (REQ-RUNTIME-003).
 */
#[ORM\Entity(repositoryClass: ApiAssertionRepository::class)]
#[ORM\Table(name: 'assertion')]
#[ORM\Index(name: 'idx_assertion_endpoint', columns: ['endpoint_id', 'sort_order'])]
class ApiAssertion implements RowVersionedInterface
{
    use RowVersionTrait;

    /** Longest target (header name, JSONPath, XPath). */
    public const MAX_TARGET_LENGTH = 512;

    /** Longest expected value (a JSON Schema included), in bytes. */
    public const MAX_EXPECTED_LENGTH = 65_536;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null; // @phpstan-ignore property.unusedType (Doctrine UnitOfWork)

    #[ORM\ManyToOne(targetEntity: ApiEndpoint::class)]
    #[ORM\JoinColumn(name: 'endpoint_id', nullable: false, onDelete: 'CASCADE')]
    private ?ApiEndpoint $endpoint = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: AssertionType::class)]
    private AssertionType $type;

    #[ORM\Column(type: Types::STRING, length: self::MAX_TARGET_LENGTH, nullable: true)]
    private ?string $target = null;

    #[ORM\Column(name: 'comparator', type: Types::STRING, length: 32, enumType: AssertionOperator::class)]
    private AssertionOperator $operator;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $expected = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER, options: ['default' => 0])]
    private int $sortOrder = 0;

    public function __construct(AssertionType $type = AssertionType::Status, AssertionOperator $operator = AssertionOperator::Equals)
    {
        $this->type     = $type;
        $this->operator = $operator;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEndpoint(): ?ApiEndpoint
    {
        return $this->endpoint;
    }

    public function setEndpoint(?ApiEndpoint $endpoint): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->endpoint = $endpoint;

        return $this;
    }

    public function getType(): AssertionType
    {
        return $this->type;
    }

    public function setType(AssertionType $type): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->type = $type;

        return $this;
    }

    public function getTarget(): ?string
    {
        return $this->target;
    }

    public function setTarget(?string $target): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->target = $target === '' ? null : $target;

        return $this;
    }

    public function getOperator(): AssertionOperator
    {
        return $this->operator;
    }

    public function setOperator(AssertionOperator $operator): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->operator = $operator;

        return $this;
    }

    public function getExpected(): ?string
    {
        return $this->expected;
    }

    public function setExpected(?string $expected): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->expected = $expected === '' ? null : $expected;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->enabled = $enabled;

        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->sortOrder = $sortOrder;

        return $this;
    }
}
