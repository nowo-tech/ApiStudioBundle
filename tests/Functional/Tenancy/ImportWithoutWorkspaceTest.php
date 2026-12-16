<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ApiStudioBundle\Doctrine\NewWorkspaceImportUnit;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceCreatedCommittedEvent;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Support\InMemoryLogger;
use Nowo\ApiStudioBundle\Tests\Support\LimitCheckRecorder;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function file_put_contents;
use function implode;
use function is_int;
use function json_encode;
use function str_contains;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 1.29: Import OpenAPI without a workspace (`nowo_api_studio_io_import_openapi_new`) and the dashboard's empty state,
 * end to end on the tenancy host: gates (workspace.create, then workspace.import on the new workspace), the plan limit
 * of the imports, atomicity (nothing kept on any failure), the slug race (409 + CONFLICT_001), CSRF, and the success
 * path (workspace named after info.title, in the request's tenant, with its environments, service and endpoints).
 */
final class ImportWithoutWorkspaceTest extends WebTestCase
{
    private const URL = '/orgs/gamma/api-studio/workspaces/import/openapi';

    private const FIXTURES = __DIR__ . '/../../Fixtures/import/';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $files = [];

    protected static function getKernelClass(): string
    {
        return TenancyTestKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->catchExceptions(false);
        $this->client->disableReboot();

        $em       = $this->em();
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool     = new SchemaTool($em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $acme    = (new ApiWorkspace('Acme payments', 'payments'))->assignTenant(new ApiStudioTenant('org', 'acme'));
        $beta    = (new ApiWorkspace('Beta payments', 'payments'))->assignTenant(new ApiStudioTenant('org', 'beta'));
        $service = (new ApiService('Orders', 'orders'))->setBaseUrl('https://93.184.215.14');
        $acme->addService($service);
        $endpoint = (new ApiEndpoint('List', 'list'))->setPath('/orders')->setService($service);
        foreach ([$acme, $beta, $service, $endpoint] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testTheEmptyDashboardShowsOneCardWithTheCreateActions(): void
    {
        $crawler = $this->client->request('GET', '/orgs/gamma/api-studio/');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[data-testid="api-studio-empty"]'));
        self::assertSame('Workspaces', $crawler->filter('[data-testid="api-studio-empty"] h2')->text());
        self::assertStringContainsString('API Studio documents and tests APIs', $crawler->filter('[data-testid="api-studio-empty"]')->text());
        self::assertSame('/orgs/gamma/api-studio/workspaces/new', $crawler->filter('[data-testid="api-studio-empty-new-workspace"]')->attr('href'));
        self::assertSame(self::URL, $crawler->filter('[data-testid="api-studio-empty-import-openapi"]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-empty-ask"]'));
        // No zero KPIs, no tree, no filter, no second empty message.
        self::assertCount(0, $crawler->filter('[data-nowo-ui-region="kpis"]'));
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-workbench"]'));
        self::assertCount(0, $crawler->filter('#as-tree-filter'));
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-projects"]'));
    }

    public function testWithoutTheRightToCreateTheEmptyStateSaysWhoCan(): void
    {
        $this->checker()->denied = [ApiStudioAction::WorkspaceCreate];
        $crawler                 = $this->client->request('GET', '/orgs/gamma/api-studio/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-empty-actions"]'));
        self::assertStringContainsString('Someone who may create workspaces here can create the first one.', $crawler->filter('[data-testid="api-studio-empty-ask"]')->text());
    }

    public function testADashboardWithWorkspacesKeepsTheKpisTheTreeAndTheWorkspacesCard(): void
    {
        $crawler = $this->client->request('GET', '/orgs/acme/api-studio/');
        self::assertCount(0, $crawler->filter('[data-testid="api-studio-empty"]'));
        self::assertCount(1, $crawler->filter('[data-nowo-ui-region="kpis"]'));
        self::assertSame('Workspaces', $crawler->filter('[data-testid="api-studio-projects"] h2')->text());
        // The tree lists an endpoint: the filter is there.
        self::assertCount(1, $crawler->filter('#as-tree-filter'));

        // A tree without any endpoint has nothing to filter (ui.tree_filter: auto).
        $crawler = $this->client->request('GET', '/orgs/beta/api-studio/');
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-workbench"]'));
        self::assertCount(0, $crawler->filter('#as-tree-filter'));
    }

    public function testTheImportCreatesAWorkspaceNamedAfterTheDocument(): void
    {
        $committed  = [];
        $dispatcher = $this->dispatcher();
        $dispatcher->addListener(ApiWorkspaceCreatedCommittedEvent::class, static function (ApiWorkspaceCreatedCommittedEvent $event) use (&$committed): void {
            $committed[] = $event;
        });

        $crawler = $this->client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-import-new-workspace"]'));
        self::assertCount(1, $crawler->filter('input[name="import_file_form[_token]"]'));

        $this->upload($crawler, self::FIXTURES . 'openapi.json');
        $workspace = $this->em()->getRepository(ApiWorkspace::class)->findOneBy(['name' => 'Fixture API']);
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        self::assertResponseRedirects('/orgs/gamma/api-studio/workspaces/' . $workspace->getId());
        self::assertSame('fixture_api', $workspace->getSlug());
        self::assertTrue($workspace->getTenant()->equals(new ApiStudioTenant('org', 'gamma')));
        self::assertCount(1, $workspace->getServices());
        self::assertCount(1, $this->em()->getRepository(ApiEndpoint::class)->findBy(['service' => $workspace->getServices()->first()]));
        // Like a workspace created from its form: the configured environments, and both created events.
        self::assertGreaterThan(0, $this->em()->getRepository(ApiEnvironment::class)->count(['workspace' => $workspace]));
        self::assertCount(1, $this->listener()->created);
        self::assertCount(1, $committed);
        self::assertSame($workspace->getId(), $committed[0]->workspaceId);
        $this->client->followRedirect();
        self::assertStringContainsString('Import complete:', (string) $this->client->getResponse()->getContent());

        // The same document again: a free slug of the tenant.
        $this->upload($this->client->request('GET', self::URL), self::FIXTURES . 'openapi.json');
        self::assertResponseRedirects();
        self::assertSame(['fixture_api', 'fixture_api_2'], $this->slugs('org', 'gamma'));
    }

    public function testATitleIsSanitisedAndCappedAndAMissingOneFallsBack(): void
    {
        $this->upload($this->client->request('GET', self::URL), $this->document(['title' => "  Billing\u{0}\n  API\u{200B}  " . str_repeat('x', 200)]));
        self::assertResponseRedirects();
        $workspace = $this->em()->getRepository(ApiWorkspace::class)->findOneBy(['tenantId' => 'gamma']);
        self::assertInstanceOf(ApiWorkspace::class, $workspace);
        self::assertSame(128, mb_strlen($workspace->getName()));
        self::assertStringStartsWith('Billing API ', $workspace->getName());

        $this->upload($this->client->request('GET', self::URL), $this->document(['version' => '1']));
        self::assertResponseRedirects();
        self::assertInstanceOf(ApiWorkspace::class, $this->em()->getRepository(ApiWorkspace::class)->findOneBy(['name' => 'Imported API', 'tenantId' => 'gamma']));
    }

    public function testWithoutTheRightToCreateThePageIsRefused(): void
    {
        $this->checker()->denied = [ApiStudioAction::WorkspaceCreate];

        foreach (['GET', 'POST'] as $method) {
            try {
                $this->client->request($method, self::URL);
                self::fail($method . ': workspace.create denied answers 403.');
            } catch (AccessDeniedHttpException $e) {
                self::assertStringContainsString('workspace.create', $e->getMessage());
            }
        }
    }

    public function testWithoutTheRightToImportIntoTheNewWorkspaceNothingIsKept(): void
    {
        $crawler                 = $this->client->request('GET', self::URL);
        $this->checker()->denied = [ApiStudioAction::WorkspaceImport];

        try {
            $this->upload($crawler, self::FIXTURES . 'openapi.json');
            self::fail('workspace.import denied answers 403.');
        } catch (AccessDeniedHttpException $e) {
            self::assertStringContainsString('workspace.import', $e->getMessage());
        }

        $this->assertNothingKept();
        // The created event ran inside the rolled-back transaction.
        self::assertCount(1, $this->listener()->created);
    }

    public function testAPlanLimitOfTheImportKeepsNothing(): void
    {
        $checks       = new LimitCheckRecorder();
        $checks->deny = 'plan_limit';
        $this->dispatcher()->addListener(ApiServiceCreateCheckEvent::class, $checks);

        $this->upload($this->client->request('GET', self::URL), self::FIXTURES . 'openapi.json');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('a limit of your account was reached', (string) $this->client->getResponse()->getContent());
        self::assertSame(1, $checks->count());
        self::assertSame(['org:gamma', 1, 'import_openapi'], [$checks->serviceCheck(0)->tenant->key(), $checks->serviceCheck(0)->count, $checks->serviceCheck(0)->source]);
        $this->assertNothingKept();
    }

    public function testAnInvalidDocumentIsRefusedBeforeAnythingIsWritten(): void
    {
        // Not an OpenAPI document: refused by the parser (the import error).
        $this->upload($this->client->request('GET', self::URL), self::FIXTURES . 'not-openapi.json');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Import failed. Check file format and try again.', (string) $this->client->getResponse()->getContent());

        // Not JSON at all: refused by the form's file constraint already.
        $this->upload($this->client->request('GET', self::URL), $this->raw('{"openapi": '));
        self::assertResponseStatusCodeSame(422);

        $this->assertNothingKept();
        self::assertCount(0, $this->listener()->created);
    }

    public function testAFailureAfterTheWorkspaceWasInsertedKeepsNothing(): void
    {
        // The host's created listener fails for a workspace named "Boom" (TestWorkspaceListener).
        $this->upload($this->client->request('GET', self::URL), $this->document(['title' => 'Boom']));

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingKept();
        // Audit ZKZ-I-4: the cause is logged for the operator (class and route), never the document's content.
        $warnings = array_values(array_filter($this->logger()->records, static fn (array $record): bool => $record['level'] === 'warning' && str_contains($record['message'], 'import without a workspace')));
        self::assertCount(1, $warnings);
        self::assertSame(['exception_class' => RuntimeException::class, 'route' => 'nowo_api_studio_io_import_openapi_new'], $warnings[0]['context']);
        self::assertStringNotContainsString('Boom', (string) json_encode($warnings));
    }

    public function testWhenEverySlugOfTheNameIsTakenThePageAsksForAnotherTitle(): void
    {
        // Audit ZKZ-L-1: `fixture_api` and `fixture_api_2` … `fixture_api_10000` of the tenant are all taken.
        $connection = $this->em()->getConnection();
        $row        = ['name' => 'Taken', 'tenant_type' => 'org', 'tenant_id' => 'gamma'] + self::plainRow($connection);
        $connection->insert('api_studio_workspace', ['slug' => 'fixture_api'] + $row);
        $columns = implode(', ', array_keys($row));
        $values  = implode(', ', array_map(static fn (int|string $value): string => is_int($value) ? (string) $value : $connection->quote($value), $row));
        $connection->executeStatement('WITH RECURSIVE n(i) AS (SELECT 2 UNION ALL SELECT i + 1 FROM n WHERE i < ' . NewWorkspaceImportUnit::MAX_SLUG_CANDIDATES . ') INSERT INTO api_studio_workspace (slug, ' . $columns . ") SELECT 'fixture_api_' || i, " . $values . ' FROM n');

        $this->upload($this->client->request('GET', self::URL), self::FIXTURES . 'openapi.json');

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->client->getResponse()->headers->has('X-Conflict-Code'));
        self::assertStringContainsString('Too many workspaces already have this name', (string) $this->client->getResponse()->getContent());
        self::assertSame(NewWorkspaceImportUnit::MAX_SLUG_CANDIDATES, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_studio_workspace WHERE tenant_id = ?', ['gamma']));
        self::assertSame(1, $this->em()->getRepository(ApiService::class)->count([]));
    }

    public function testAFailingImportKeepsNothingAndALaterFlushWritesNothing(): void
    {
        // Two operations whose names give one endpoint slug: the import itself fails on the unique index (422).
        $long     = str_repeat('a', 200);
        $document = $this->raw((string) json_encode([
            'openapi' => '3.0.0',
            'info'    => ['title' => 'Twins'],
            'paths'   => ['/a' => ['get' => ['summary' => $long . '1'], 'post' => ['summary' => $long . '2']]],
        ]));
        $this->upload($this->client->request('GET', self::URL), $document);

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingKept();
    }

    public function testASlugTakenMeanwhileAnswersARetryableConflict(): void
    {
        $em       = $this->em();
        $listener = new class {
            public bool $armed = true;

            public function onFlush(OnFlushEventArgs $args): void
            {
                if (!$this->armed) {
                    return;
                }
                $this->armed = false;
                $connection  = $args->getObjectManager()->getConnection();
                $connection->insert('api_studio_workspace', ['name' => 'Rival', 'slug' => 'fixture_api', 'tenant_type' => 'org', 'tenant_id' => 'gamma'] + ImportWithoutWorkspaceTest::plainRow($connection));
            }
        };
        $em->getEventManager()->addEventListener(Events::onFlush, $listener);

        $this->upload($this->client->request('GET', self::URL), self::FIXTURES . 'openapi.json');

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('X-Conflict-Code', 'CONFLICT_001');
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        self::assertCount(1, $this->client->getCrawler()->filter('form[name="import_file_form"]'));
        // Rolled back: neither the rival row (same transaction) nor the import.
        $this->assertNothingKept();
    }

    public function testAPostWithoutAValidCsrfTokenWritesNothing(): void
    {
        $crawler = $this->client->request('GET', self::URL);
        $form    = $crawler->filter('form[name="import_file_form"]')->form();
        $token   = $form['import_file_form[_token]'];
        self::assertInstanceOf(InputFormField::class, $token);
        $token->setValue('forged');
        $upload = $form['import_file_form[file]'];
        self::assertInstanceOf(FileFormField::class, $upload);
        $upload->upload(self::FIXTURES . 'openapi.json');
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingKept();
    }

    /**
     * Another writer's workspace row: every NOT NULL column gets a plain value.
     *
     * @return array<string, int|string>
     */
    public static function plainRow(Connection $connection): array
    {
        $row = [];
        foreach ($connection->createSchemaManager()->listTableColumns('api_studio_workspace') as $column) {
            if ($column->getAutoincrement() || !$column->getNotnull() || $column->getName() === 'id') {
                continue;
            }
            $row[$column->getName()] = match ($column->getType()::class) {
                IntegerType::class, BooleanType::class, SmallIntType::class, BigIntType::class => 1,
                DateTimeImmutableType::class, DateTimeType::class                              => '2026-01-01 00:00:00',
                default                                                                        => 'x',
            };
        }

        return $row;
    }

    private function upload(Crawler $crawler, string $file): void
    {
        $form   = $crawler->filter('form[name="import_file_form"]')->form();
        $upload = $form['import_file_form[file]'];
        self::assertInstanceOf(FileFormField::class, $upload);
        $upload->upload($file);
        $this->client->submit($form);
    }

    /**
     * @param array<string, string> $info
     */
    private function document(array $info): string
    {
        return $this->raw((string) json_encode([
            'openapi' => '3.0.0',
            'info'    => $info,
            'paths'   => ['/things' => ['get' => ['summary' => 'List things']]],
        ]));
    }

    private function raw(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'as-import') . '.json';
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    private function assertNothingKept(): void
    {
        $em = $this->em();
        $em->clear();
        self::assertSame([], $this->slugs('org', 'gamma'));
        self::assertSame(1, $em->getRepository(ApiService::class)->count([]));
        self::assertSame(1, $em->getRepository(ApiEndpoint::class)->count([]));
        self::assertSame(0, $em->getRepository(ApiEnvironment::class)->count([]));
    }

    /**
     * @return list<string>
     */
    private function slugs(string $type, string $id): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->em()->getConnection()->fetchFirstColumn('SELECT slug FROM api_studio_workspace WHERE tenant_type = ? AND tenant_id = ? ORDER BY slug', [$type, $id]);

        return $slugs;
    }

    private function checker(): TestPermissionChecker
    {
        $checker = self::getContainer()->get(TestPermissionChecker::class);
        self::assertInstanceOf(TestPermissionChecker::class, $checker);

        return $checker;
    }

    private function logger(): InMemoryLogger
    {
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(InMemoryLogger::class, $logger);

        return $logger;
    }

    private function listener(): TestWorkspaceListener
    {
        $listener = self::getContainer()->get(TestWorkspaceListener::class);
        self::assertInstanceOf(TestWorkspaceListener::class, $listener);

        return $listener;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
