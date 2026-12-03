<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\TenantServiceCounter;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as SymfonyEventDispatcherInterface;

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
     * Whether the checks are asked at all (an event dispatcher is wired); false = no limit.
     */
    public function asksChecks(): bool
    {
        return $this->dispatcher instanceof EventDispatcherInterface;
    }

    /**
     * Whether a host listener may answer {@see ApiRequestRunCheckEvent} (1.27.0, Beacon Q-AS-1): false without a
     * dispatcher or when a Symfony dispatcher has no listener for it; true otherwise (a PSR-only dispatcher cannot be
     * asked, so it counts as wired: the callers then fail closed).
     */
    public function hasRunCheckListeners(): bool
    {
        if (!$this->dispatcher instanceof EventDispatcherInterface) {
            return false;
        }

        return !$this->dispatcher instanceof SymfonyEventDispatcherInterface || $this->dispatcher->hasListeners(ApiRequestRunCheckEvent::class);
    }

    /**
     * Asks {@see ApiServiceCreateCheckEvent} for `$count` new services in `$workspace` (nothing asked for 0). Call it
     * inside the write unit with its entity manager: the event's `serviceCount()` counts and locks through it (without
     * one, `serviceCount()` throws).
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkServiceCreate(ApiWorkspace $workspace, int $count, string $source, ?EntityManagerInterface $manager = null): void
    {
        $this->checkServiceCreateFor($workspace->getId(), $workspace->getTenant(), $workspace->getScope()?->value, $count, $source, $manager);
    }

    /**
     * Same as {@see checkServiceCreate()} by ids (a workspace the same write creates has no id yet).
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkServiceCreateFor(?int $workspaceId, ApiStudioTenant $tenant, ?string $scope, int $count, string $source, ?EntityManagerInterface $manager = null): void
    {
        if ($count <= 0 || !$this->dispatcher instanceof EventDispatcherInterface) {
            return;
        }

        $event = new ApiServiceCreateCheckEvent($workspaceId, $tenant, $count, $source, $this->authorization?->actorId(), $scope, self::counter($manager, $tenant));
        $this->dispatcher->dispatch($event);
        $reason = $event->getReason();
        if ($reason !== null) {
            throw new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_SERVICE_CREATE, $reason);
        }
    }

    /**
     * Asks {@see ApiWorkspaceMoveCheckEvent} before `$workspace` moves to `$toTenant` / `$toScope` (1.26.0, Beacon Q3).
     * Call it inside the move's write unit, after the workspace row is locked, with that unit's entity manager.
     *
     * @throws ApiStudioLimitDeniedException when a listener refuses
     */
    public function checkWorkspaceMove(ApiWorkspace $workspace, ApiStudioTenant $toTenant, ?string $toScope, string $source, EntityManagerInterface $manager): void
    {
        if (!$this->dispatcher instanceof EventDispatcherInterface) {
            return;
        }

        $event = new ApiWorkspaceMoveCheckEvent(
            (int) $workspace->getId(),
            $workspace->getTenant(),
            $toTenant,
            $workspace->getScope()?->value,
            $toScope,
            $workspace->getServices()->count(),
            $source,
            $this->authorization?->actorId(),
            self::counter($manager, $toTenant),
        );
        $this->dispatcher->dispatch($event);
        $reason = $event->getReason();
        if ($reason !== null) {
            throw new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_WORKSPACE_MOVE, $reason);
        }
    }

    /**
     * @return (Closure(): int)|null
     */
    private static function counter(?EntityManagerInterface $manager, ApiStudioTenant $tenant): ?Closure
    {
        return $manager instanceof EntityManagerInterface ? static fn (): int => TenantServiceCounter::count($manager, $tenant) : null;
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
