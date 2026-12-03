<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Scope;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Command\RunCollectionCommand;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Scope\WorkspaceScope;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Functional\Tenancy\TestPermissionChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function sprintf;

/**
 * 1.27.0 `nowo:api-studio:run` with tenancy and host scopes on: the workspace is the one with that slug in exactly the
 * given tenant and scope (a look-alike tenant or another scope is not it), and `--as` asks the host's permission
 * checker for `workspace.run`; the run is recorded with that actor.
 */
final class RunCommandScopeTest extends WebTestCase
{
    private const BASE = ['workspace' => 'payments', '--tenant-type' => 'org', '--tenant-id' => 'acme', '--scope' => 'project:beta', '--service' => 'orders'];

    protected static function getKernelClass(): string
    {
        return ScopeTestKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel(['environment' => 'runner']);
        $manager  = $this->manager();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $tool     = new SchemaTool($manager);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $acme  = new ApiStudioTenant('org', 'acme');
        $beta  = (new ApiWorkspace('Beta payments', 'payments'))->assignTenant($acme)->assignScope(new WorkspaceScope('project:beta'));
        $alpha = (new ApiWorkspace('Alpha payments', 'payments'))->assignTenant($acme)->assignScope(new WorkspaceScope('project:alpha'));
        $zeta  = (new ApiWorkspace('Zeta payments', 'payments'))->assignTenant(new ApiStudioTenant('org', 'zeta'))->assignScope(new WorkspaceScope('project:beta'));
        foreach ([$beta, $alpha, $zeta] as $workspace) {
            $service = (new ApiService('Orders', 'orders'))->setBaseUrl('https://93.184.215.14');
            $workspace->addService($service);
            $manager->persist($workspace);
            $manager->persist($service);
            $manager->persist((new ApiEndpoint('List', 'list'))->setPath('/orders')->setService($service));
        }
        $manager->flush();
        $manager->clear();
        $this->checker()->denied = [];
    }

    public function testTheRunIsInTheExactTenantAndScopeAndRecordsTheActor(): void
    {
        $tester = $this->tester();

        self::assertSame(0, $tester->execute(self::BASE + ['--as' => 'u:42']), $tester->getDisplay());
        $run = $this->manager()->getRepository(ApiRun::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(ApiRun::class, $run);
        self::assertSame(['Beta payments', 'u:42', 'cli'], [$run->getWorkspace()->getName(), $run->getStartedBy(), $run->getSource()]);

        self::assertSame(0, $tester->execute(self::BASE), 'without --as: the operator, no actor');
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function notIt(): iterable
    {
        yield 'look-alike tenant' => [['--tenant-id' => 'ACME']];
        yield 'another tenant type' => [['--tenant-type' => 'team']];
        yield 'no scope (tenant level)' => [['--scope' => '']];
        yield 'look-alike scope' => [['--scope' => 'project:Beta']];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('notIt')]
    public function testAnotherTenantOrScopeIsNotFound(array $override): void
    {
        $tester = $this->tester();

        self::assertSame(RunCollectionCommand::EXIT_REFUSED, $tester->execute($override + self::BASE));
        self::assertStringContainsString('Workspace not found (or not allowed).', $tester->getDisplay());
    }

    public function testTheHostCheckerDecidesForTheActor(): void
    {
        $this->checker()->denied = [ApiStudioAction::WorkspaceRun];
        $tester                  = $this->tester();

        self::assertSame(RunCollectionCommand::EXIT_REFUSED, $tester->execute(self::BASE + ['--as' => 'u:42']));
        self::assertStringContainsString('Workspace not found (or not allowed).', $tester->getDisplay());
        self::assertSame(0, $this->manager()->getRepository(ApiRun::class)->count([]));
    }

    public function testWithoutViewAllTheRunListAndPagesArePerUser(): void
    {
        self::assertSame(0, $this->tester()->execute(self::BASE + ['--as' => 'u:42']));
        $run = $this->manager()->getRepository(ApiRun::class)->findOneBy([]);
        self::assertInstanceOf(ApiRun::class, $run);
        $base = sprintf('/orgs/acme/projects/beta/api-studio/workspaces/%d/runs', $run->getWorkspace()->getId());

        self::ensureKernelShutdown();
        $client = self::createClient(['environment' => 'runner']);
        $client->disableReboot();
        $client->request('GET', $base);
        self::assertStringContainsString('Orders', (string) $client->getResponse()->getContent(), 'history.view_all: every run');

        // An anonymous viewer without history.view_all owns no run: none listed, the page of one is 404.
        $checker = $client->getContainer()->get(TestPermissionChecker::class);
        self::assertInstanceOf(TestPermissionChecker::class, $checker);
        $checker->denied = [ApiStudioAction::HistoryViewAll];
        $client->request('GET', $base);
        self::assertStringContainsString('No runs yet.', (string) $client->getResponse()->getContent());
        $client->request('GET', sprintf('%s/%d', $base, (int) $run->getId()));
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    private function tester(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find('nowo:api-studio:run'));
    }

    private function checker(): TestPermissionChecker
    {
        $checker = self::getContainer()->get(TestPermissionChecker::class);
        self::assertInstanceOf(TestPermissionChecker::class, $checker);

        return $checker;
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
