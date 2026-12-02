<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional;

use Nowo\ApiStudioBundle\Entity\ApiRequestHistory;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Tests\Support\LimitCheckRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function json_decode;
use function json_encode;
use function sprintf;

/**
 * 1.26.0 (AS-LIMITS-1): the studio's entry points ask ApiServiceCreateCheckEvent before a service is written and
 * ApiRequestRunCheckEvent before a request is sent; a refusal writes / sends nothing and answers a clean error.
 */
final class LimitCheckEventsTest extends StudioWebTestCase
{
    private const FIXTURES = __DIR__ . '/../Fixtures/import/';

    private LimitCheckRecorder $checks;

    protected function setUp(): void
    {
        parent::setUp();
        // One kernel for the whole test: the listeners below stay registered.
        $this->client->disableReboot();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $this->checks = new LimitCheckRecorder();
        $dispatcher->addListener(ApiServiceCreateCheckEvent::class, $this->checks);
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, $this->checks);
    }

    public function testNewServiceIsAskedAndARefusalAnswersTheForm422(): void
    {
        $this->checks->deny = 'plan_limit';
        $crawler            = $this->client->request('GET', $this->workspaceUrl('/services/new'));
        $this->client->submit($crawler->filter('form[name="api_service_form"]')->form([
            'api_service_form[name]'    => 'Orders API',
            'api_service_form[slug]'    => 'orders',
            'api_service_form[baseUrl]' => 'https://orders.example.test',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This service was not created: a limit of your account was reached. Nothing was saved.', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->entityManager()->getRepository(ApiService::class)->findOneBy(['slug' => 'orders']));
        self::assertSame(1, $this->checks->count());
        $check = $this->checks->serviceCheck(0);
        self::assertSame([$this->ids['workspace'], '', 1, 'new_service'], [$check->workspaceId, $check->tenant->key(), $check->count, $check->source]);

        // Allowed: created as before.
        $this->checks->deny = null;
        $this->client->submit($this->client->getCrawler()->filter('form[name="api_service_form"]')->form());
        self::assertResponseRedirects();
        self::assertInstanceOf(ApiService::class, $this->entityManager()->getRepository(ApiService::class)->findOneBy(['slug' => 'orders']));
        self::assertSame(2, $this->checks->count());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function workspaceImports(): iterable
    {
        yield 'openapi' => ['/import/openapi', 'openapi.json', 'import_openapi'];
        yield 'postman' => ['/import/postman', 'postman.json', 'import_postman'];
    }

    #[DataProvider('workspaceImports')]
    public function testAWorkspaceImportIsAskedAndARefusalAnswers422(string $path, string $file, string $source): void
    {
        $services           = $this->entityManager()->getRepository(ApiService::class)->count([]);
        $this->checks->deny = 'plan_limit';
        $this->upload($this->workspaceUrl($path), $file);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This service was not created: a limit of your account was reached. Nothing was saved.', (string) $this->client->getResponse()->getContent());
        self::assertSame($services, $this->entityManager()->getRepository(ApiService::class)->count([]));
        self::assertSame(1, $this->checks->count());
        $check = $this->checks->serviceCheck(0);
        self::assertSame([$this->ids['workspace'], 1, $source], [$check->workspaceId, $check->count, $check->source]);
    }

    #[DataProvider('workspaceImports')]
    public function testAnImportIntoAServiceAddsNoServiceAndAsksNothing(string $path, string $file): void
    {
        $this->checks->deny = 'plan_limit';
        $this->upload($this->workspaceUrl(sprintf('/services/%d%s', $this->ids['service'], $path)), $file);

        self::assertResponseRedirects($this->serviceUrl());
        self::assertSame(0, $this->checks->count());
    }

    public function testARefusedRunSendsNothingAndAnswers403(): void
    {
        $crawler = $this->client->request('GET', $this->endpointUrl());
        $token   = (string) $crawler->filter('#api-studio-tester')->attr('data-csrf-token');
        $history = $this->entityManager()->getRepository(ApiRequestHistory::class)->count([]);

        $this->checks->deny = 'runs_exhausted';
        $this->client->request('POST', '/api-studio/execute/' . $this->ids['endpoint'], server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'This request was not sent: a limit of your account was reached.', 'code' => 'runs_exhausted'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame($history, $this->entityManager()->getRepository(ApiRequestHistory::class)->count([]));
        self::assertSame(1, $this->checks->count());
        $check = $this->checks->runCheck(0);
        self::assertSame([$this->ids['endpoint'], $this->ids['service'], $this->ids['workspace'], '', 'console'], [$check->endpointId, $check->serviceId, $check->workspaceId, $check->tenant->key(), $check->source]);
    }

    public function testAnInvalidRunIsAnsweredBeforeTheCheck(): void
    {
        $crawler = $this->client->request('GET', $this->endpointUrl());
        $token   = (string) $crawler->filter('#api-studio-tester')->attr('data-csrf-token');

        $this->client->request('POST', '/api-studio/execute/' . $this->ids['endpoint'], server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['environment_id' => 999999]));

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->checks->count());
    }

    private function upload(string $url, string $file): void
    {
        $crawler = $this->client->request('GET', $url);
        $form    = $crawler->filter('form[name="import_file_form"]')->form();
        $upload  = $form['import_file_form[file]'];
        self::assertInstanceOf(FileFormField::class, $upload);
        $upload->upload(self::FIXTURES . $file);
        $this->client->submit($form);
    }
}
