<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use DateTimeImmutable;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;

/**
 * Dispatched once a collection run finished and its run row was written (1.27.0, spec 004 FR-TEST-008), e.g. for a
 * host notification. Ids, the outcome and counts only (REQ-ARCH-001 rules 3 and 4): no endpoint names, URLs, bodies,
 * assertion values or the run check's reason.
 */
final readonly class ApiRunCompletedEvent
{
    public function __construct(
        public int $runId,
        public int $workspaceId,
        public ApiStudioTenant $tenant,
        public ?int $serviceId,
        public ?int $folderId,
        public ?int $environmentId,
        /** `ui` (studio pages) or `cli` (`nowo:api-studio:run`). */
        public string $source,
        /** {@see RunStatus} value: `passed`, `failed` or `denied`. */
        public string $status,
        public int $requests,
        public int $passed,
        public int $failed,
        public int $assertionsPassed,
        public int $assertionsFailed,
        /** Opaque actor id; null for anonymous users and in the CLI without `--as`. */
        public ?string $actorId = null,
        public DateTimeImmutable $occurredAt = new DateTimeImmutable(),
    ) {
    }
}
