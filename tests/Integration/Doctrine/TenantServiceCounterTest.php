<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Integration\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\TenantServiceCounter;
use Nowo\ApiStudioBundle\Doctrine\TenantSqlFilter;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Security\ApiStudioScope;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Support\ScopeOrmTrait;
use PHPUnit\Framework\TestCase;

/**
 * 1.26.0 (Beacon Q4): the serviceCount() behind the check events counts a tenant's services in every scope, exactly,
 * with the request's tenant SQL filter suspended (and restored), inside a transaction with locking reads.
 */
final class TenantServiceCounterTest extends TestCase
{
    use ScopeOrmTrait;

    public function testCountsTheTenantsServicesInEveryScopeExactly(): void
    {
        $em = $this->scopeEntityManager($this->sqliteScopeRegistry());
        $this->workspace($em, new ApiStudioTenant('org', 'acme'), 'one', null, 2);
        $this->workspace($em, new ApiStudioTenant('org', 'acme'), 'two', 'project:a', 1);
        $this->workspace($em, new ApiStudioTenant('org', 'ACME'), 'look-alike', null, 4);
        $this->workspace($em, new ApiStudioTenant('org', 'beta'), 'other', null, 1);

        self::assertSame(3, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'acme')));
        self::assertSame(4, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'ACME')));
        self::assertSame(0, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'empty')));

        // The request's filter (tenant beta, one scope) never narrows the count, and stays on afterwards.
        $filter = $em->getFilters()->enable(TenantSqlFilter::NAME);
        self::assertInstanceOf(TenantSqlFilter::class, $filter);
        TenantSqlFilter::configure($filter, new ApiStudioScope(new ApiStudioTenant('org', 'beta'), true, null, new WorkspaceScope('project:b'), true));
        $em->getConnection()->beginTransaction();
        self::assertSame(3, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'acme')));
        // Audit ZHO-L1: the locked path counts the services of the tenant's own workspaces only, keys compared exactly.
        self::assertSame(4, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'ACME')));
        self::assertSame(0, TenantServiceCounter::count($em, new ApiStudioTenant('org', 'empty')));
        $em->getConnection()->commit();
        self::assertTrue($em->getFilters()->isEnabled(TenantSqlFilter::NAME));
        self::assertSame($filter, $em->getFilters()->getFilter(TenantSqlFilter::NAME));
    }

    public function testWithoutTenancyEveryServiceCounts(): void
    {
        $em = $this->scopeEntityManager($this->sqliteScopeRegistry(false));
        $this->workspace($em, null, 'one', null, 2);
        $this->workspace($em, null, 'two', null, 1);

        self::assertSame(3, TenantServiceCounter::count($em, ApiStudioTenant::instance()));
        $em->getConnection()->beginTransaction();
        self::assertSame(3, TenantServiceCounter::count($em, ApiStudioTenant::instance()));
        $em->getConnection()->rollBack();
    }

    private function workspace(EntityManagerInterface $em, ?ApiStudioTenant $tenant, string $slug, ?string $scope, int $services): void
    {
        $workspace = new ApiWorkspace($slug, $slug);
        if ($tenant instanceof ApiStudioTenant) {
            $workspace->assignTenant($tenant);
        }
        $workspace->assignScope($scope !== null ? new WorkspaceScope($scope) : null);
        for ($i = 1; $i <= $services; ++$i) {
            $workspace->addService(new ApiService('S' . $i, 's' . $i));
        }
        $em->persist($workspace);
        $em->flush();
    }
}
