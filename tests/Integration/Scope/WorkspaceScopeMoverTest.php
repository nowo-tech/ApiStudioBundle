<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Integration\Scope;

use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SqliteDriver;
use InvalidArgumentException;
use LogicException;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceScopeChangedEvent;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Scope\WorkspaceScopeMover;
use Nowo\ApiStudioBundle\Scope\WorkspaceSlugTakenException;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Support\MysqlSpyConnection;
use Nowo\ApiStudioBundle\Tests\Support\ScopeManagerRegistry;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * 1.17: the host moves a workspace between scopes; the unique key decides a slug collision, the event follows the
 * commit.
 */
final class WorkspaceScopeMoverTest extends TestCase
{
    use ScopeOrmTrait;

    private ScopeManagerRegistry $registry;

    /** @var array<int, ApiWorkspaceScopeChangedEvent> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->registry = $this->sqliteScopeRegistry();
    }

    public function testMovesAWorkspaceIntoAScopeAndBack(): void
    {
        $id = $this->workspace('payments', null);

        $this->mover()->move($id, new WorkspaceScope('project:alpha'));
        self::assertSame('project:alpha', $this->reload($id)->getScope()?->value);
        self::assertCount(1, $this->events);
        self::assertSame([$id, null, 'project:alpha', 'org:acme'], [$this->events[0]->workspaceId, $this->events[0]->from, $this->events[0]->to, $this->events[0]->tenant->key()]);

        $this->mover()->move($id, null);
        self::assertNull($this->reload($id)->getScope());
        self::assertSame(['project:alpha', null], [$this->events[1]->from, $this->events[1]->to]);
    }

    public function testReadCommittedIsAskedOnlyWhenACheckDispatcherIsWired(): void
    {
        foreach ([false => 0, true => 1] as $wired => $sets) {
            $spy            = new MysqlSpyConnection(['driver' => 'pdo_sqlite', 'memory' => true], new SqliteDriver(), $this->scopeConfiguration());
            $this->registry = $this->sqliteScopeRegistry(true, $spy);
            $id             = $this->workspace('payments' . (int) $wired, null);

            $mover = new WorkspaceScopeMover($this->registry, null, true, new EventDispatcher(), limits: $wired ? new ApiStudioLimitGuard(new EventDispatcher()) : null);
            $mover->move($id, new WorkspaceScope('project:alpha'));

            self::assertSame($sets, $spy->readCommittedSets);
        }
    }

    public function testMovingToTheSameScopeChangesNothing(): void
    {
        $id = $this->workspace('payments', 'project:alpha');

        $this->mover()->move($id, new WorkspaceScope('project:alpha'));
        self::assertSame([], $this->events);
    }

    public function testASlugTakenInTheTargetScopeIsRefusedAndNothingChanges(): void
    {
        $this->workspace('payments', 'project:alpha');
        $id = $this->workspace('payments', null);

        try {
            $this->mover()->move($id, new WorkspaceScope('project:alpha'));
            self::fail('Expected the slug collision.');
        } catch (WorkspaceSlugTakenException $e) {
            self::assertSame($id, $e->workspaceId);
        }
        self::assertNull($this->reload($id)->getScope());
        self::assertSame([], $this->events);
    }

    /**
     * Beacon Q3: ApiWorkspaceMoveCheckEvent is asked under the row lock before anything moves; a refusal throws and
     * changes nothing (no scope changed event). serviceCount() counts the tenant's services.
     */
    public function testAMoveCheckIsAskedAndARefusalMovesNothing(): void
    {
        $id = $this->workspace('payments', null, 2);
        $this->workspace('orders', 'project:beta', 1);
        $dispatcher = new EventDispatcher();
        $checks     = [];
        $limit      = 3;
        $dispatcher->addListener(ApiWorkspaceMoveCheckEvent::class, function (ApiWorkspaceMoveCheckEvent $event) use (&$checks, &$limit): void {
            $checks[] = [$event, $event->serviceCount(), $this->scopeEntityManager($this->registry)->getConnection()->isTransactionActive()];
            if ($event->serviceCount() + $event->movedServices > $limit) {
                $event->deny('plan_limit');
            }
        });
        $dispatcher->addListener(ApiWorkspaceScopeChangedEvent::class, function (ApiWorkspaceScopeChangedEvent $event): void {
            $this->events[] = $event;
        });
        $mover = new WorkspaceScopeMover($this->registry, null, true, $dispatcher, null, new ApiStudioLimitGuard($dispatcher));

        try {
            $mover->move($id, new WorkspaceScope('project:alpha'));
            self::fail('Expected the refusal.');
        } catch (ApiStudioLimitDeniedException $denied) {
            self::assertSame(ApiStudioLimitDeniedException::CHECK_WORKSPACE_MOVE, $denied->check);
        }
        self::assertNull($this->reload($id)->getScope());
        self::assertSame([], $this->events);
        self::assertCount(1, $checks);
        [$event, $count, $inTransaction] = $checks[0];
        self::assertSame([$id, 'org:acme', 'org:acme', null, 'project:alpha', 2, 'scope_mover', null], [$event->workspaceId, $event->fromTenant->key(), $event->toTenant->key(), $event->fromScope, $event->toScope, $event->movedServices, $event->source, $event->actorId]);
        self::assertSame(3, $count);
        self::assertTrue($inTransaction);

        $limit = 5;
        $mover->move($id, new WorkspaceScope('project:alpha'));
        self::assertSame('project:alpha', $this->reload($id)->getScope()?->value);
    }

    public function testAnUnknownWorkspaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->mover()->move(999, null);
    }

    public function testScopesMustBeOn(): void
    {
        $this->expectException(LogicException::class);
        (new WorkspaceScopeMover($this->registry))->move(1, null);
    }

    private function mover(): WorkspaceScopeMover
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ApiWorkspaceScopeChangedEvent::class, function (ApiWorkspaceScopeChangedEvent $event): void {
            $this->events[] = $event;
        });

        return new WorkspaceScopeMover($this->registry, null, true, $dispatcher);
    }

    private function workspace(string $slug, ?string $scope, int $services = 0): int
    {
        $em        = $this->scopeEntityManager($this->registry);
        $workspace = (new ApiWorkspace('W', $slug))->assignTenant(new ApiStudioTenant('org', 'acme'))->assignScope($scope !== null ? new WorkspaceScope($scope) : null);
        for ($i = 1; $i <= $services; ++$i) {
            $workspace->addService(new ApiService('S' . $i, 's' . $i));
        }
        $em->persist($workspace);
        $em->flush();
        $em->clear();

        return (int) $workspace->getId();
    }

    private function reload(int $id): ApiWorkspace
    {
        $em = $this->scopeEntityManager($this->registry);
        $em->clear();
        $workspace = $em->find(ApiWorkspace::class, $id);
        self::assertInstanceOf(ApiWorkspace::class, $workspace);

        return $workspace;
    }
}
