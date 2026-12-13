<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiEnvironmentVariable;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\HttpMethod;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Repository\ApiRunRepository;
use Nowo\ApiStudioBundle\Tests\Functional\App\EntityManagerTestKernel;
use Nowo\ApiStudioBundle\Tests\Functional\App\TestHostSecretSource;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;

use function getmypid;
use function is_file;
use function json_encode;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

/**
 * 1.27.0 on a host with a host secret source and `history.scope: user`: a run resolves the host secret per request on
 * the server (sent to the service's origin only, masked in the stored rows), a reference the host does not resolve fails
 * that request.
 */
final class RunnerHostTest extends TestCase
{
    private const REFERENCE = '{{secret:vault/payments-gateway}}';

    private ?EntityManagerTestKernel $kernel = null;

    private string $file = '';

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testHostSecretsAreResolvedPerRequest(): void
    {
        $this->file = sprintf('%s/nowo_api_studio_runner_host_%d.sqlite', sys_get_temp_dir(), (int) getmypid());
        if (is_file($this->file)) {
            unlink($this->file);
        }
        $this->kernel = new EntityManagerTestKernel(
            ['dbal' => ['url' => 'sqlite:///' . $this->file], 'orm' => ['auto_mapping' => true]],
            ['secrets' => ['source' => TestHostSecretSource::class], 'history' => ['scope' => 'user'], 'runner' => ['enabled' => true]],
        );
        $this->kernel->boot();
        $registry = $this->container()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());

        $workspace = new ApiWorkspace('Payments', 'payments');
        $service   = (new ApiService('Gateway', 'gateway'))->setBaseUrl('https://93.184.215.14');
        $workspace->addService($service);
        $endpoint    = (new ApiEndpoint('Echo', 'echo'))->setMethod(HttpMethod::Get)->setPath('/echo')->setHeaders(['X-Host-Token' => '{{hostToken}}'])->setService($service);
        $environment = new ApiEnvironment('Prod', 'prod');
        $workspace->addEnvironment($environment);
        $environment->addVariable((new ApiEnvironmentVariable('hostToken', self::REFERENCE))->setSecret(true));
        foreach ([$workspace, $service, $endpoint, $environment] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        $ids = [(int) $workspace->getId(), (int) $service->getId(), (int) $environment->getId()];
        $manager->clear();

        $source = $this->container()->get(TestHostSecretSource::class);
        self::assertInstanceOf(TestHostSecretSource::class, $source);
        $value           = 'hs-REDACTED-TEST-runner';
        $source->secrets = ['vault/payments-gateway' => $value];

        self::assertNotNull($this->kernel);

        $client = new KernelBrowser($this->kernel);
        $client->disableReboot();
        $run = $this->runOnce($client, $manager, $ids);
        self::assertSame(RunStatus::Passed, $run->getStatus());
        self::assertNull($run->getStartedBy(), 'anonymous');
        self::assertCount(1, $source->calls);
        self::assertSame('https://93.184.215.14', $source->calls[0]->targetOrigin);
        $rows = $manager->getConnection()->fetchAllAssociative('SELECT * FROM api_studio_request_history');
        self::assertCount(1, $rows);
        self::assertStringNotContainsString($value, (string) json_encode($rows));
        self::assertStringNotContainsString($value, (string) json_encode($manager->getConnection()->fetchAllAssociative('SELECT * FROM api_studio_run_result')));

        // The per-user filter of the run list (the pages: RunCommandScopeTest, with a host checker).
        $repository = $manager->getRepository(ApiRun::class);
        self::assertInstanceOf(ApiRunRepository::class, $repository);
        $stored = $manager->find(ApiWorkspace::class, $ids[0]);
        self::assertInstanceOf(ApiWorkspace::class, $stored);
        self::assertSame([1, 0, 0], [$repository->countRuns($stored, false, null), $repository->countRuns($stored, true, 'u:someone'), $repository->countRuns($stored, true, null)]);

        // The host refuses the reference for this workspace: that request fails, nothing unresolved is sent.
        $source->allowedWorkspaces = [$ids[0] + 1000];
        $refused                   = $this->runOnce($client, $manager, $ids);
        self::assertSame(RunStatus::Failed, $refused->getStatus());
        $result = $manager->getRepository(ApiRunResult::class)->findOneBy(['run' => $refused]);
        self::assertInstanceOf(ApiRunResult::class, $result);
        self::assertSame([ApiRunResult::OUTCOME_FAILED, null], [$result->getOutcome(), $result->getResponseStatus()]);
    }

    /**
     * @param array{0: int, 1: int, 2: int} $ids
     */
    private function runOnce(KernelBrowser $client, EntityManagerInterface $manager, array $ids): ApiRun
    {
        $client->catchExceptions(false);
        $crawler = $client->request('GET', sprintf('/api-studio/workspaces/%d/services/%d/run', $ids[0], $ids[1]));
        $client->submit($crawler->filter('form[name="run_form"]')->form(['run_form[environment]' => (string) $ids[2]]));
        self::assertSame(302, $client->getResponse()->getStatusCode());
        $manager->clear();
        $run = $manager->getRepository(ApiRun::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(ApiRun::class, $run);

        return $run;
    }

    private function container(): ContainerInterface
    {
        self::assertInstanceOf(EntityManagerTestKernel::class, $this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }
}
