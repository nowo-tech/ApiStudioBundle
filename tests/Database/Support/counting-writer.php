<?php

declare(strict_types=1);

/*
 * A second counting writer for the real-database limit tests (1.26.0, audit ZHO-I4): the bundle's own WorkspaceSeeder
 * in its own PHP process and session, with a plan listener that calls serviceCount(), so two real counting writers
 * race. One command per line on STDIN, answers on STDOUT:
 *
 *   SEED <tenant type> <tenant id> <workspace slug> <service slug> <limit>
 *        adds the service to the existing workspace; prints "COUNTING" once, right before its first serviceCount()
 *        (the workspace row is locked by then), then one of "CREATED", "DENIED <reason>", "FAILED <exception class>"
 *   EXIT stops
 *
 * Usage: php counting-writer.php <database url>
 */

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Nowo\ApiStudioBundle\Doctrine\TablePrefixSubscriber;
use Nowo\ApiStudioBundle\Doctrine\TenantSqlFilter;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Seed\ServiceSeed;
use Nowo\ApiStudioBundle\Seed\WorkspaceSeed;
use Nowo\ApiStudioBundle\Seed\WorkspaceSeeder;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tests\Support\ScopeManagerRegistry;
use Symfony\Component\EventDispatcher\EventDispatcher;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$url = $argv[1] ?? '';

if ($url === '') {
    throw new InvalidArgumentException('Usage: php counting-writer.php <database url>');
}

// The same mapping as ScopeOrmTrait (tenancy and scopes on, table prefix api_studio_).
$config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 3) . '/src/Entity'], true, sys_get_temp_dir() . '/nowo_api_studio_test_proxies');
if (\PHP_VERSION_ID >= 80400) {
    $config->enableNativeLazyObjects(true);
}
$config->addFilter(TenantSqlFilter::NAME, TenantSqlFilter::class);
$connection = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url), $config);
$connection->executeStatement(str_starts_with($url, 'pgsql') ? "SET lock_timeout = '15s'" : 'SET SESSION innodb_lock_wait_timeout = 15');
$registry = new ScopeManagerRegistry($connection, static function (Connection $connection) use ($config): EntityManagerInterface {
    $em = new EntityManager($connection, $config, new EventManager());
    $em->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixSubscriber('api_studio_', true, false, false, false, true));

    return $em;
});

fwrite(\STDOUT, "READY\n");

while (($line = fgets(\STDIN)) !== false) {
    $words = explode(' ', rtrim($line, "\r\n"));
    if ($words[0] !== 'SEED' || count($words) !== 6) {
        break;
    }

    [, $type, $id, $workspace, $service, $limit] = $words;
    $announced                                   = false;
    $dispatcher                                  = new EventDispatcher();
    $dispatcher->addListener(ApiServiceCreateCheckEvent::class, static function (ApiServiceCreateCheckEvent $event) use (&$announced, $limit): void {
        if (!$announced) {
            $announced = true;
            fwrite(\STDOUT, "COUNTING\n");
        }
        if ($event->serviceCount() + $event->count > (int) $limit) {
            $event->deny('plan_limit');
        }
    });
    $seeder = new WorkspaceSeeder($registry, null, true, true, false, backoffMicroseconds: 1000, limits: new ApiStudioLimitGuard($dispatcher));

    try {
        $seeder->seed(new WorkspaceSeed($workspace, ucfirst($workspace), new ApiStudioTenant($type, $id), null, null, [new ServiceSeed($service, ucfirst($service), 'https://api.example.test')]));
        fwrite(\STDOUT, "CREATED\n");
    } catch (ApiStudioLimitDeniedException $denied) {
        fwrite(\STDOUT, 'DENIED ' . $denied->reason . "\n");
    } catch (Throwable $failure) {
        fwrite(\STDOUT, 'FAILED ' . $failure::class . "\n");
    }
}

$connection->close();
