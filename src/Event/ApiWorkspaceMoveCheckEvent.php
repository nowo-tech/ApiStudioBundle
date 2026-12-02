<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use Closure;
use LogicException;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asked before a workspace moves to another tenant or scope (1.26.0, Beacon Q3), so a host that limits services per
 * tenant or scope can refuse a move that would put the target over its plan. Dispatched (by class name) inside the
 * move's write unit, after the workspace row is locked and before anything moves, by `nowo:api-studio:tenant:move`
 * (`source` `tenant_move`) and `WorkspaceScopeMover::move()` (`scope_mover`). {@see deny()} refuses: nothing moves,
 * the command fails with the reason and the mover throws {@see ApiStudioLimitDeniedException}. No listener: no limit.
 *
 * Ids and scalars only (REQ-ARCH-001 rules 3 and 4). A scope change keeps the tenant (`fromTenant` equals `toTenant`).
 */
final class ApiWorkspaceMoveCheckEvent extends Event
{
    use LimitCheckDenialTrait;

    /** Longest reason code. */
    public const MAX_REASON_LENGTH = 64;

    /** The `nowo:api-studio:tenant:move` command. */
    public const SOURCE_TENANT_MOVE = 'tenant_move';

    /** `WorkspaceScopeMover::move()`. */
    public const SOURCE_SCOPE_MOVER = 'scope_mover';

    private ?int $serviceCount = null;

    /**
     * @param (Closure(): int)|null $counter counts the target tenant's services under a lock (called at most once)
     */
    public function __construct(
        public readonly int $workspaceId,
        public readonly ApiStudioTenant $fromTenant,
        public readonly ApiStudioTenant $toTenant,
        /** Scope value before the move; null at tenant level. */
        public readonly ?string $fromScope,
        /** Scope value after the move; null at tenant level. */
        public readonly ?string $toScope,
        /** Services the workspace holds (they move with it). */
        public readonly int $movedServices,
        /** One of the `SOURCE_*` constants. */
        public readonly string $source,
        /** Opaque actor id of the signed-in user; null in the CLI or for a host call without one. */
        public readonly ?string $actorId = null,
        private readonly ?Closure $counter = null,
    ) {
    }

    /**
     * Services the target tenant stores now, every scope included, before the move. For a tenant move compare
     * `serviceCount() + $movedServices` with the limit; a scope change keeps the tenant, so the moved services are
     * already counted (compare per scope with your own data if you limit per scope). Lazy and locked per tenant inside
     * the write unit, like {@see ApiServiceCreateCheckEvent::serviceCount()}.
     *
     * @throws LogicException when the check was asked without an entity manager
     */
    public function serviceCount(): int
    {
        if (!$this->counter instanceof Closure) {
            throw new LogicException('serviceCount() is not available: this check was asked without the entity manager of its write unit.');
        }

        // @igor-ignore - Per-dispatch event object; not shared worker state.
        return $this->serviceCount ??= ($this->counter)();
    }
}
