<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service;

use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Asks the limit check events before a service is written or a request is sent (1.26.0, AS-LIMITS-1) and turns a
 * refusal into {@see ApiStudioLimitDeniedException}. Without an event dispatcher nothing is asked (no limit). The actor
 * is the signed-in user's opaque id ({@see ApiStudioAuthorization::actorId()}; null in the CLI). Stateless
 * (worker-safe): one event object per call.
 */
final readonly class ApiStudioLimitGuard
{
    public function __construct(
        private ?EventDispatcherInterface $dispatcher = null,
        private ?ApiStudioAuthorization $authorization = null,
    ) {
    }

    /**
     * Asks {@see ApiServiceCreateCheckEvent} for `$count` new services in `$workspace` (nothing asked for 0).
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkServiceCreate(ApiWorkspace $workspace, int $count, string $source): void
    {
        $this->checkServiceCreateFor($workspace->getId(), $workspace->getTenant(), $workspace->getScope()?->value, $count, $source);
    }

    /**
     * Same as {@see checkServiceCreate()} by ids (a workspace the same write creates has no id yet).
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkServiceCreateFor(?int $workspaceId, ApiStudioTenant $tenant, ?string $scope, int $count, string $source): void
    {
        if ($count <= 0 || !$this->dispatcher instanceof EventDispatcherInterface) {
            return;
        }

        $event = new ApiServiceCreateCheckEvent($workspaceId, $tenant, $count, $source, $this->authorization?->actorId(), $scope);
        $this->dispatcher->dispatch($event);
        $reason = $event->getReason();
        if ($reason !== null) {
            throw new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_SERVICE_CREATE, $reason);
        }
    }

    /**
     * Asks {@see ApiRequestRunCheckEvent} before `$endpoint` is sent by the signed-in user.
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkRequestRun(ApiEndpoint $endpoint, string $source): void
    {
        $service   = $endpoint->getService();
        $workspace = $service?->getWorkspace();

        $this->checkRequestRunFor(new ScriptRunTarget(
            (int) $endpoint->getId(),
            $service?->getId(),
            $workspace?->getId(),
            $workspace?->getTenant() ?? ApiStudioTenant::instance(),
            $this->authorization?->actorId(),
        ), $source);
    }

    /**
     * Asks {@see ApiRequestRunCheckEvent} for a run described by ids (the server runner's {@see ScriptRunTarget}).
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkRequestRunFor(ScriptRunTarget $target, string $source): void
    {
        if (!$this->dispatcher instanceof EventDispatcherInterface) {
            return;
        }

        $event = new ApiRequestRunCheckEvent($target->endpointId, $target->serviceId, $target->workspaceId, $target->tenant, $target->actorId, $source);
        $this->dispatcher->dispatch($event);
        $reason = $event->getReason();
        if ($reason !== null) {
            throw new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_REQUEST_RUN, $reason);
        }
    }
}
