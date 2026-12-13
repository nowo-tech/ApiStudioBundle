<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiEnvironmentVariable;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\AssertionOperator;
use Nowo\ApiStudioBundle\Enum\AssertionType;
use Nowo\ApiStudioBundle\Enum\HttpMethod;
use Nowo\ApiStudioBundle\Tests\Functional\StudioWebTestCase;

use function sprintf;

/**
 * 1.27.0 functional base: the "runner" kernel (assertions and collection runs on, outbound HTTP mocked by
 * RunnerHttpResponses) and a "runs" workspace: service "Orders" (public IP base URL) with the endpoints `json`
 * (asserted: status 200, `$.id` = 7), `xml` (asserted: XPath), `fail` (500, no assertion) and a disabled one; an
 * environment "prod" with a secret variable.
 */
abstract class RunnerTestCase extends StudioWebTestCase
{
    /** @var array{workspace: int, service: int, empty: int, json: int, xml: int, fail: int, environment: int, folder: int|null} */
    protected array $run;

    protected static function clientOptions(): array
    {
        return ['environment' => static::kernelEnvironment()];
    }

    protected static function kernelEnvironment(): string
    {
        return 'runner';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $manager   = $this->entityManager();
        $workspace = new ApiWorkspace('Runs', 'runs');
        $service   = (new ApiService('Orders', 'orders'))->setBaseUrl('https://93.184.215.14');
        $empty     = (new ApiService('Empty', 'empty'))->setBaseUrl('https://93.184.215.14');
        $workspace->addService($service);
        $workspace->addService($empty);
        $environment = new ApiEnvironment('Prod', 'prod');
        $workspace->addEnvironment($environment);
        $environment->addVariable((new ApiEnvironmentVariable('apiKey', 'k-123456789'))->setSecret(true));
        $folder = null;
        if (static::kernelEnvironment() === 'runner_folders') {
            $folder = (new ApiFolder('Billing'))->setService($service);
            $manager->persist($folder);
        }
        $json = (new ApiEndpoint('Get order', 'get-order'))->setMethod(HttpMethod::Get)->setPath('/json')->setSortOrder(1)->setService($service);
        $xml  = (new ApiEndpoint('Get invoice', 'get-invoice'))->setMethod(HttpMethod::Get)->setPath('/xml')->setSortOrder(2)->setService($service)->setFolder($folder);
        $fail = (new ApiEndpoint('Broken', 'broken'))->setMethod(HttpMethod::Get)->setPath('/fail')->setSortOrder(3)->setService($service);
        $off  = (new ApiEndpoint('Disabled', 'disabled'))->setMethod(HttpMethod::Get)->setPath('/json')->setService($service)->setEnabled(false);
        foreach ([$workspace, $service, $empty, $environment, $json, $xml, $fail, $off] as $entity) {
            $manager->persist($entity);
        }
        $manager->persist((new ApiAssertion(AssertionType::Status, AssertionOperator::Equals))->setExpected('200')->setEndpoint($json));
        $manager->persist((new ApiAssertion(AssertionType::JsonPath, AssertionOperator::Equals))->setTarget('$.id')->setExpected('7')->setEndpoint($json)->setSortOrder(1));
        $manager->persist((new ApiAssertion(AssertionType::Body, AssertionOperator::Contains))->setExpected('never')->setEndpoint($json)->setEnabled(false));
        $manager->persist((new ApiAssertion(AssertionType::XPath, AssertionOperator::Equals))->setTarget('//s:Code')->setExpected('7')->setEndpoint($xml));
        $manager->flush();

        $this->run = [
            'workspace'   => (int) $workspace->getId(),
            'service'     => (int) $service->getId(),
            'empty'       => (int) $empty->getId(),
            'json'        => (int) $json->getId(),
            'xml'         => (int) $xml->getId(),
            'fail'        => (int) $fail->getId(),
            'environment' => (int) $environment->getId(),
            'folder'      => $folder?->getId(),
        ];
        $manager->clear();
    }

    protected function runsUrl(string $suffix = ''): string
    {
        return $this->workspaceUrl($suffix, $this->run['workspace']);
    }

    protected function assertionsUrl(string $suffix = '', ?int $endpoint = null): string
    {
        return $this->runsUrl(sprintf('/services/%d/endpoints/%d/assertions%s', $this->run['service'], $endpoint ?? $this->run['json'], $suffix));
    }

    protected function lastRun(): ApiRun
    {
        $this->entityManager()->clear();
        $run = $this->entityManager()->getRepository(ApiRun::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(ApiRun::class, $run);

        return $run;
    }

    /**
     * @return list<ApiRunResult>
     */
    protected function results(ApiRun $run): array
    {
        /** @var list<ApiRunResult> $results */
        $results = $this->entityManager()->getRepository(ApiRunResult::class)->findBy(['run' => $run], ['sequence' => 'ASC']);

        return $results;
    }
}
