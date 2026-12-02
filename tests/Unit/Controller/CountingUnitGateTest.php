<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Controller;

use ArrayObject;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\ApiStudioBundle\Controller\ApiServiceController;
use Nowo\ApiStudioBundle\Controller\ImportExportController;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Model\ImportResult;
use Nowo\ApiStudioBundle\Repository\ApiEnvironmentRepository;
use Nowo\ApiStudioBundle\Repository\ApiServiceRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\EnvironmentContextBuilder;
use Nowo\ApiStudioBundle\Service\ImportExport\DocumentParser;
use Nowo\ApiStudioBundle\Service\ImportExport\EnvironmentVariableExporter;
use Nowo\ApiStudioBundle\Service\ImportExport\EnvironmentVariableImporter;
use Nowo\ApiStudioBundle\Service\ImportExport\OpenApiExporter;
use Nowo\ApiStudioBundle\Service\ImportExport\OpenApiImporter;
use Nowo\ApiStudioBundle\Service\ImportExport\PostmanCollectionImporter;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit ZHQ-I2 (1.26.0): New service and the imports ask for READ COMMITTED only when a check dispatcher is wired
 * (`ApiStudioLimitGuard::asksChecks()`): a platform mock counts the `SET TRANSACTION` statements.
 */
final class CountingUnitGateTest extends TestCase
{
    public function testNewServiceAsksReadCommittedOnlyWhenWired(): void
    {
        foreach ([false => 0, true => 1] as $wired => $sets) {
            $counter       = new ArrayObject(['sets' => 0]);
            $entityManager = $this->entityManager($counter);
            $controller    = new ApiServiceController(
                $this->createMock(ApiWorkspaceRepository::class),
                $this->createMock(ApiServiceRepository::class),
                $entityManager,
                new EnvironmentContextBuilder(),
                limits: $wired ? new ApiStudioLimitGuard(new EventDispatcher()) : null,
            );
            $controller->setContainer(new Container());

            $created = (new ReflectionMethod($controller, 'createService'))->invoke($controller, $this->createMock(FormInterface::class), new ApiWorkspace('W', 'w'), new ApiService('S', 's'));

            self::assertTrue($created);
            self::assertSame($sets, $counter['sets']);
        }
    }

    public function testImportsAskReadCommittedOnlyWhenWired(): void
    {
        foreach ([false => 0, true => 1] as $wired => $sets) {
            $counter       = new ArrayObject(['sets' => 0]);
            $entityManager = $this->entityManager($counter);
            $translator    = $this->createMock(TranslatorInterface::class);
            $parser        = new DocumentParser();
            $controller    = new ImportExportController(
                $this->createMock(ApiWorkspaceRepository::class),
                $this->createMock(ApiServiceRepository::class),
                $this->createMock(ApiEnvironmentRepository::class),
                $entityManager,
                new OpenApiImporter($parser, $entityManager),
                new OpenApiExporter($parser),
                new PostmanCollectionImporter($parser, $entityManager),
                new EnvironmentVariableImporter($parser, $entityManager),
                new EnvironmentVariableExporter($parser),
                $translator,
                limits: $wired ? new ApiStudioLimitGuard(new EventDispatcher()) : null,
            );
            $request = new Request();
            $request->setSession(new Session(new MockArraySessionStorage()));
            $stack = new RequestStack();
            $stack->push($request);
            $router = $this->createMock(UrlGeneratorInterface::class);
            $router->method('generate')->willReturn('/done');
            $container = new Container();
            $container->set('request_stack', $stack);
            $container->set('router', $router);
            $controller->setContainer($container);
            $form = $this->createMock(FormInterface::class);
            $form->method('isSubmitted')->willReturn(true);
            $form->method('isValid')->willReturn(true);

            (new ReflectionMethod($controller, 'handleImport'))->invoke($controller, $request, $form, static fn (): ImportResult => new ImportResult(), new ApiWorkspace('W', 'w'), 'import.title');

            self::assertSame($sets, $counter['sets']);
        }
    }

    /**
     * @param ArrayObject<string, int> $counter
     */
    private function entityManager(ArrayObject $counter): EntityManagerInterface
    {
        $spy        = $counter;
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('fetchOne')->willReturn('ROW');
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use ($spy): int {
            if ($sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
                ++$spy['sets'];
            }

            return 0;
        });
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $query = $this->createMock(Query::class);
        $query->method('setParameter')->willReturnSelf();
        $query->method('setLockMode')->willReturnSelf();
        $query->method('getScalarResult')->willReturn([]);
        $manager->method('createQuery')->willReturn($query);

        return $manager;
    }
}
