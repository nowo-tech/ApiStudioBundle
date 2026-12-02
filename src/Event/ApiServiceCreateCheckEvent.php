<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asked before services are written (1.26.0, AS-LIMITS-1), so a host enforces its plan limits (e.g. services per
 * tenant) on every path that adds a service instead of a list of routes. Dispatched (by class name) inside the write
 * unit, before the flush, by the *New service* page, the OpenAPI and Postman imports, the seed API
 * (`WorkspaceSeeder`) and the `nowo:api-studio:seed-demo` command. {@see deny()} refuses the write: nothing is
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

    /** Longest reason code. */
    public const MAX_REASON_LENGTH = 64;

    public const SOURCE_NEW_SERVICE = 'new_service';

    public const SOURCE_IMPORT_OPENAPI = 'import_openapi';

    public const SOURCE_IMPORT_POSTMAN = 'import_postman';

    /** The seed API (`WorkspaceSeeder::seed()`). */
    public const SOURCE_SEED = 'seed';

    /** The `nowo:api-studio:seed-demo` command. */
    public const SOURCE_DEMO_SEED = 'demo_seed';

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
    ) {
    }
}
