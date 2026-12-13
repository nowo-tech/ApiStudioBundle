<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Nowo\ApiStudioBundle\Command\RunCollectionCommand;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Runner\RunPlan;
use Nowo\ApiStudioBundle\Runner\RunRefusedException;
use Nowo\ApiStudioBundle\Tests\Functional\StudioWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * 1.27.0: with `runner.enabled: false` (the default) the assertion and run pages answer 404, the pages link neither, and
 * the CLI refuses.
 */
final class RunnerOffTest extends StudioWebTestCase
{
    public function testThePagesAnswer404AndAreNotLinked(): void
    {
        $this->client->catchExceptions(true);
        $crawler = $this->client->request('GET', $this->serviceUrl());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-run-collection"], [data-testid="api-studio-runs-link"]'));
        $crawler = $this->client->request('GET', $this->endpointUrl());
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-assertions"]'));

        foreach ([$this->endpointUrl('/assertions'), $this->endpointUrl('/assertions/new'), $this->serviceUrl('/run'), $this->workspaceUrl('/runs'), $this->workspaceUrl('/runs/1')] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    public function testTheCliRefuses(): void
    {
        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nowo:api-studio:run'));

        self::assertSame(RunCollectionCommand::EXIT_REFUSED, $tester->execute(['workspace' => 'demo', '--service' => '1']));
        self::assertStringContainsString('Collection runs are not enabled', $tester->getDisplay());

        // The runner itself refuses too (a host calling it directly).
        $runner  = self::getContainer()->get(CollectionRunner::class);
        $service = $this->entityManager()->find(ApiService::class, $this->ids['service']);
        self::assertInstanceOf(CollectionRunner::class, $runner);
        self::assertInstanceOf(ApiService::class, $service);
        $this->expectExceptionObject(new RunRefusedException(RunRefusedException::DISABLED));
        $runner->run(new RunPlan($service));
    }
}
