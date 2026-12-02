<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Integration\Command;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Command\SeedDemoCommand;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEndpointTranslation;
use Nowo\ApiStudioBundle\Entity\ApiRequestExample;
use Nowo\ApiStudioBundle\Entity\ApiResponseExample;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Repository\ApiServiceRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\DemoSeedService;
use Nowo\ApiStudioBundle\Tests\Support\InMemoryOrmTrait;
use Nowo\ApiStudioBundle\Tests\Support\LimitCheckRecorder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_map;
use function sort;

/**
 * The demo seed is idempotent on a real database and --fresh rebuilds it from scratch.
 */
final class SeedDemoCommandTest extends TestCase
{
    use InMemoryOrmTrait;

    public function testSeedTwiceThenFresh(): void
    {
        $em         = $this->createEntityManager();
        $registry   = $this->createRegistry($em);
        $workspaces = new ApiWorkspaceRepository($registry);
        $tester     = new CommandTester(new SeedDemoCommand(new DemoSeedService($em, $workspaces, new ApiServiceRepository($registry))));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Demo API Studio data seeded.', $tester->getDisplay());
        $counts = $this->counts($em);
        self::assertSame(1, $counts[ApiWorkspace::class]);
        self::assertGreaterThanOrEqual(5, $counts[ApiService::class]);
        self::assertGreaterThan(0, $counts[ApiRequestExample::class]);
        self::assertGreaterThan(0, $counts[ApiResponseExample::class]);
        self::assertGreaterThan(0, $counts[ApiEndpointTranslation::class]);

        // Re-seeding the same database (managed and reloaded entities) adds nothing.
        $tester->execute([]);
        self::assertSame($counts, $this->counts($em));
        $em->clear();
        $tester->execute([]);
        self::assertSame($counts, $this->counts($em));

        $em->clear();
        $before = $workspaces->findOneBy(['slug' => 'demo']);
        self::assertInstanceOf(ApiWorkspace::class, $before);
        $oldId = $before->getId();

        self::assertSame(Command::SUCCESS, $tester->execute(['--fresh' => true]));
        self::assertSame($counts, $this->counts($em));
        $after = $workspaces->findOneBy(['slug' => 'demo']);
        self::assertInstanceOf(ApiWorkspace::class, $after);
        self::assertNotSame($oldId, $after->getId());
    }

    /**
     * Audit ZHM-I3: DemoSeedService::SERVICE_SLUGS (what the limit check counts) is exactly the set of services the demo
     * seeds, so a demo service added later cannot drift from the count.
     */
    public function testServiceSlugsAreTheSeededServices(): void
    {
        $em       = $this->createEntityManager();
        $registry = $this->createRegistry($em);
        $tester   = new CommandTester(new SeedDemoCommand(new DemoSeedService($em, new ApiWorkspaceRepository($registry), new ApiServiceRepository($registry))));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $em->clear();
        $seeded = array_map(static fn (ApiService $service): string => $service->getSlug(), (new ApiServiceRepository($registry))->findAll());
        $listed = DemoSeedService::SERVICE_SLUGS;
        sort($seeded);
        sort($listed);
        self::assertSame($listed, $seeded);
    }

    /**
     * 1.26.0 (AS-LIMITS-1): the demo asks ApiServiceCreateCheckEvent for the services it lacks before writing anything;
     * a refusal fails the command and writes nothing (with --fresh: removes nothing either).
     */
    public function testServiceCreateCheckBeforeAnythingIsWritten(): void
    {
        $em           = $this->createEntityManager();
        $registry     = $this->createRegistry($em);
        $workspaces   = new ApiWorkspaceRepository($registry);
        $dispatcher   = new EventDispatcher();
        $checks       = new LimitCheckRecorder();
        $checks->deny = 'plan_limit';
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, $checks);
        $tester = new CommandTester(new SeedDemoCommand(new DemoSeedService($em, $workspaces, new ApiServiceRepository($registry), null, new ApiStudioLimitGuard($dispatcher))));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('The service was not created', $tester->getDisplay());
        self::assertStringContainsString('(plan_limit)', $tester->getDisplay());
        $first = $checks->serviceCheck(0);
        self::assertSame([null, '', 6, 'demo_seed'], [$first->workspaceId, $first->tenant->key(), $first->count, $first->source]);
        self::assertSame(0, $this->counts($em)[ApiWorkspace::class]);

        $checks->deny = null;
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $counts = $this->counts($em);
        self::assertSame(2, $checks->count());

        // Every demo service exists: a re-run adds none and asks nothing.
        $em->clear();
        $tester->execute([]);
        self::assertSame(2, $checks->count());

        // --fresh recreates all of them: asked for all, and a refusal removes nothing.
        $checks->deny = 'plan_limit';
        self::assertSame(Command::FAILURE, $tester->execute(['--fresh' => true]));
        self::assertSame(3, $checks->count());
        self::assertSame(6, $checks->serviceCheck(2)->count);
        self::assertSame($counts, $this->counts($em));
    }

    /**
     * @return array<class-string, int>
     */
    private function counts(EntityManagerInterface $em): array
    {
        $counts = [];
        foreach ([ApiWorkspace::class, ApiService::class, ApiEndpoint::class, ApiEndpointTranslation::class, ApiRequestExample::class, ApiResponseExample::class] as $class) {
            $counts[$class] = (int) $em->createQuery('SELECT COUNT(e) FROM ' . $class . ' e')->getSingleScalarResult();
        }

        return $counts;
    }
}
