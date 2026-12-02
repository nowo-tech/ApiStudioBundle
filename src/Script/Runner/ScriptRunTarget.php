<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Script\Runner;

use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;

/**
 * The endpoint a server script run belongs to and who runs it (1.26.0, AS-LIMITS-1): with it on
 * {@see ScriptRunRequest::$target}, every `pm.sendRequest` of the run asks {@see ApiRequestRunCheckEvent}
 * (source `server_script`) before it is sent. Ids only.
 */
final readonly class ScriptRunTarget
{
    public function __construct(
        public int $endpointId,
        public ?int $serviceId,
        public ?int $workspaceId,
        public ApiStudioTenant $tenant,
        /** Opaque actor id of who runs the scripts; null when unknown. */
        public ?string $actorId = null,
    ) {
    }
}
