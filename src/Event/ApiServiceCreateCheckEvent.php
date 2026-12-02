<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use Closure;
use LogicException;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asked before services are written (1.26.0, AS-LIMITS-1), so a host enforces its plan limits (e.g. services per
 * tenant) on every path that adds a service instead of a list of routes. Dispatched (by class name) inside the write
 * unit (one transaction, the workspace row locked first), before the flush, by the *New service* page, the OpenAPI and
 * Postman imports and the seed API (`WorkspaceSeeder`); the `nowo:api-studio:seed-demo` command asks before it writes
 * or removes anything. A listener may lock or count its own rows there: they stay locked until the services are
 * committed, so concurrent creates are counted one after the other. {@see deny()} refuses the write: nothing is
 * written, the page answers its form again with 422, an import 422 in its dialog or page, the seed API and the command
 * throw {@see ApiStudioLimitDeniedException}. No listener: no limit.
 *
 * Ids and scalars only (REQ-ARCH-001 rules 3 and 4): never a name, URL or document content. `$count` is how many
 * services the write adds: 1 for *New service* and for an import that creates its service (0 is never dispatched:
 * an import into an existing service adds none), the new services of a seed (services matched by slug add nothing).
 */
final class ApiServiceCreateCheckEvent extends Event
{
    use LimitCheckDenialTrait;

    private ?int $serviceCount = null;

    /** Longest reason code. */
    public const MAX_REASON_LENGTH = 64;

    public const SOURCE_NEW_SERVICE = 'new_service';

    public const SOURCE_IMPORT_OPENAPI = 'import_openapi';

    public const SOURCE_IMPORT_POSTMAN = 'import_postman';

    /** The seed API (`WorkspaceSeeder::seed()`). */
    public const SOURCE_SEED = 'seed';

    /** The `nowo:api-studio:seed-demo` command. */
    public const SOURCE_DEMO_SEED = 'demo_seed';

    /**
     * @param (Closure(): int)|null $counter counts the tenant's services under a lock (called at most once)
     */
    public function __construct(
        /** Workspace the services go to; null only when the demo seed creates its workspace in the same write. */
        public readonly ?int $workspaceId,
        public readonly ApiStudioTenant $tenant,
        /** Services the write adds (at least 1). */
        public readonly int $count,
        /** One of the `SOURCE_*` constants. */
        public readonly string $source,
        /** Opaque actor id of the signed-in user (`history.actor_resolver`, else `u:` + identifier); null in the CLI or anonymous. */
        public readonly ?string $actorId = null,
        /** Scope value of the workspace (`scope.enabled`); null at tenant level. */
        public readonly ?string $scope = null,
        private readonly ?Closure $counter = null,
    ) {
    }

    /**
     * Services the tenant stores now, every scope included (without tenancy: every service), before this write: compare
     * `serviceCount() + $count` with the plan limit. Lazy (counted on the first call only, once per event) and locked
     * per tenant inside the write unit until the write commits, so two creates racing for the last free place are
     * counted one after the other (an advisory lock on PostgreSQL, the tenant's workspace rows elsewhere).
     *
     * @throws LogicException when the check was asked without an entity manager (a host calling ApiStudioLimitGuard
     *                        without one)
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
