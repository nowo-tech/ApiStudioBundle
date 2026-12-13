<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * 1.26.0 (AS-LIMITS-1): the guard asks the limit check events and turns a refusal into ApiStudioLimitDeniedException.
 */
final class ApiStudioLimitGuardTest extends TestCase
{
    public function testWithoutADispatcherNothingIsAsked(): void
    {
        $guard = new ApiStudioLimitGuard();

        $guard->checkServiceCreate($this->workspace(), 1, ApiServiceCreateCheckEvent::SOURCE_NEW_SERVICE);
        $guard->checkRequestRun($this->endpoint(), ApiRequestRunCheckEvent::SOURCE_CONSOLE);
        $guard->checkRequestRunFor(new ScriptRunTarget(1, null, null, ApiStudioTenant::instance()), ApiRequestRunCheckEvent::SOURCE_SERVER_SCRIPT);

        self::assertFalse($guard->asksChecks());
        self::assertTrue((new ApiStudioLimitGuard(new EventDispatcher()))->asksChecks());
    }

    /**
     * 1.27.0 (Beacon Q-AS-1): whether a run-check listener is wired decides if the server runner refuses an untargeted
     * pm.sendRequest. A PSR-only dispatcher cannot tell, so it counts as wired (fail closed).
     */
    public function testHasRunCheckListeners(): void
    {
        self::assertFalse((new ApiStudioLimitGuard())->hasRunCheckListeners());
        $dispatcher = new EventDispatcher();
        self::assertFalse((new ApiStudioLimitGuard($dispatcher))->hasRunCheckListeners());
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static function (): void {});
        self::assertFalse((new ApiStudioLimitGuard($dispatcher))->hasRunCheckListeners(), 'another check event does not count');
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static function (): void {});
        self::assertTrue((new ApiStudioLimitGuard($dispatcher))->hasRunCheckListeners());
        $psr = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        self::assertTrue((new ApiStudioLimitGuard($psr))->hasRunCheckListeners());
    }

    public function testServiceCreateIsAskedWithTheWorkspaceIdsAndTheActor(): void
    {
        $dispatcher = new EventDispatcher();
        $seen       = [];
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static function (ApiServiceCreateCheckEvent $event) use (&$seen): void {
            $seen[] = $event;
        });
        $workspace = $this->workspace(new ApiStudioTenant('organization', 'org-1'));
        $workspace->assignScope(new WorkspaceScope('project-9'));

        (new ApiStudioLimitGuard($dispatcher, $this->authorization('alice')))->checkServiceCreate($workspace, 2, ApiServiceCreateCheckEvent::SOURCE_IMPORT_POSTMAN);

        self::assertCount(1, $seen);
        self::assertSame(42, $seen[0]->workspaceId);
        self::assertSame('organization:org-1', $seen[0]->tenant->key());
        self::assertSame('project-9', $seen[0]->scope);
        self::assertSame(2, $seen[0]->count);
        self::assertSame('import_postman', $seen[0]->source);
        self::assertSame('u:alice', $seen[0]->actorId);
    }

    public function testNoServiceAddedIsNeverAsked(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static function (): never {
            self::fail('A write that adds no service must not be checked.');
        });

        (new ApiStudioLimitGuard($dispatcher))->checkServiceCreateFor(null, ApiStudioTenant::instance(), null, 0, ApiServiceCreateCheckEvent::SOURCE_SEED);

        $this->expectNotToPerformAssertions();
    }

    public function testARefusedServiceCreateThrows(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static fn (ApiServiceCreateCheckEvent $event) => $event->deny('plan_limit'));

        try {
            (new ApiStudioLimitGuard($dispatcher))->checkServiceCreateFor(null, ApiStudioTenant::instance(), null, 6, ApiServiceCreateCheckEvent::SOURCE_DEMO_SEED);
            self::fail('A refusal must throw.');
        } catch (ApiStudioLimitDeniedException $denied) {
            self::assertSame(ApiStudioLimitDeniedException::CHECK_SERVICE_CREATE, $denied->check);
            self::assertSame('plan_limit', $denied->reason);
        }
    }

    public function testRunCheckCarriesTheEndpointServiceWorkspaceAndTenant(): void
    {
        $dispatcher = new EventDispatcher();
        $seen       = [];
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static function (ApiRequestRunCheckEvent $event) use (&$seen): void {
            $seen[] = $event;
        });
        $workspace = $this->workspace(new ApiStudioTenant('organization', 'org-1'));
        $endpoint  = $this->endpoint($workspace);

        (new ApiStudioLimitGuard($dispatcher, $this->authorization('bob')))->checkRequestRun($endpoint, ApiRequestRunCheckEvent::SOURCE_CONSOLE);

        self::assertCount(1, $seen);
        self::assertSame([9, 5, 42, 'organization:org-1', 'u:bob', 'console'], [$seen[0]->endpointId, $seen[0]->serviceId, $seen[0]->workspaceId, $seen[0]->tenant->key(), $seen[0]->actorId, $seen[0]->source]);
    }

    public function testRunCheckOfAnEndpointOutsideAnyServiceIsTheInstanceTenant(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static fn (ApiRequestRunCheckEvent $event) => $event->deny('runs_exhausted'));
        $endpoint = new ApiEndpoint('Orphan', 'orphan');
        (new ReflectionProperty(ApiEndpoint::class, 'id'))->setValue($endpoint, 3);

        try {
            (new ApiStudioLimitGuard($dispatcher))->checkRequestRun($endpoint, ApiRequestRunCheckEvent::SOURCE_SCRIPT);
            self::fail('A refusal must throw.');
        } catch (ApiStudioLimitDeniedException $denied) {
            self::assertSame(ApiStudioLimitDeniedException::CHECK_REQUEST_RUN, $denied->check);
            self::assertSame('runs_exhausted', $denied->reason);
        }
    }

    /**
     * Beacon Q3: the move check carries the source and target tenant / scope, the services moving, the actor and the
     * source; a refusal throws; without a dispatcher nothing is asked.
     */
    public function testWorkspaceMoveIsAskedAndARefusalThrows(): void
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $from    = $this->workspace(new ApiStudioTenant('organization', 'org-1'));
        $from->assignScope(new WorkspaceScope('project-9'));
        $from->addService(new ApiService('A', 'a'))->addService(new ApiService('B', 'b'));

        (new ApiStudioLimitGuard())->checkWorkspaceMove($from, new ApiStudioTenant('organization', 'org-2'), null, ApiWorkspaceMoveCheckEvent::SOURCE_TENANT_MOVE, $manager);

        $dispatcher = new EventDispatcher();
        $seen       = [];
        $dispatcher->addListener(ApiWorkspaceMoveCheckEvent::class, static function (ApiWorkspaceMoveCheckEvent $event) use (&$seen): void {
            $seen[] = $event;
            $event->deny('plan_limit');
        });

        try {
            (new ApiStudioLimitGuard($dispatcher, $this->authorization('alice')))->checkWorkspaceMove($from, new ApiStudioTenant('organization', 'org-2'), 'project-1', ApiWorkspaceMoveCheckEvent::SOURCE_TENANT_MOVE, $manager);
            self::fail('A refusal must throw.');
        } catch (ApiStudioLimitDeniedException $denied) {
            self::assertSame(ApiStudioLimitDeniedException::CHECK_WORKSPACE_MOVE, $denied->check);
            self::assertSame('plan_limit', $denied->reason);
        }

        self::assertCount(1, $seen);
        self::assertSame(
            [42, 'organization:org-1', 'organization:org-2', 'project-9', 'project-1', 2, 'tenant_move', 'u:alice'],
            [$seen[0]->workspaceId, $seen[0]->fromTenant->key(), $seen[0]->toTenant->key(), $seen[0]->fromScope, $seen[0]->toScope, $seen[0]->movedServices, $seen[0]->source, $seen[0]->actorId],
        );
    }

    public function testRunCheckByIdsUsesTheTargetsActor(): void
    {
        $dispatcher = new EventDispatcher();
        $seen       = [];
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static function (ApiRequestRunCheckEvent $event) use (&$seen): void {
            $seen[] = $event;
        });

        (new ApiStudioLimitGuard($dispatcher, $this->authorization('signed-in')))->checkRequestRunFor(new ScriptRunTarget(1, 2, 3, ApiStudioTenant::instance(), 'u:runner'), ApiRequestRunCheckEvent::SOURCE_SERVER_SCRIPT);

        self::assertCount(1, $seen);
        self::assertSame('u:runner', $seen[0]->actorId);
        self::assertSame('server_script', $seen[0]->source);
    }

    private function workspace(ApiStudioTenant $tenant = new ApiStudioTenant('', '')): ApiWorkspace
    {
        $workspace = (new ApiWorkspace('Mine', 'mine'))->assignTenant($tenant);
        (new ReflectionProperty(ApiWorkspace::class, 'id'))->setValue($workspace, 42);

        return $workspace;
    }

    private function endpoint(?ApiWorkspace $workspace = null): ApiEndpoint
    {
        $service = new ApiService('Api', 'api');
        (new ReflectionProperty(ApiService::class, 'id'))->setValue($service, 5);
        ($workspace ?? $this->workspace())->addService($service);
        $endpoint = new ApiEndpoint('Get', 'get');
        (new ReflectionProperty(ApiEndpoint::class, 'id'))->setValue($endpoint, 9);
        $service->addEndpoint($endpoint);

        return $endpoint;
    }

    private function authorization(string $user): ApiStudioAuthorization
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));

        return new ApiStudioAuthorization(tokenStorage: $tokens);
    }
}
