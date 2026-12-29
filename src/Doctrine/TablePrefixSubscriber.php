<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironmentVariable;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiRequestHistory;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiScriptVariable;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;

use function in_array;
use function is_array;
use function is_string;

/**
 * Applies the configured table prefix to all Api Studio entity tables and indexes.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class TablePrefixSubscriber
{
    private const ENTITY_NAMESPACE = 'Nowo\\ApiStudioBundle\\Entity\\';

    public function __construct(
        private readonly string $tablePrefix,
        private readonly bool $tenancy = false,
        private readonly bool $historyActor = false,
        private readonly bool $folders = false,
        private readonly bool $scriptLevels = false,
        private readonly bool $scopes = false,
        /** 1.27.0 `runner.enabled`: the assertion, run and run result tables. */
        private readonly bool $runner = false,
    ) {
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();
        if (!str_starts_with($metadata->getName(), self::ENTITY_NAMESPACE)) {
            return;
        }

        if ($this->tenancy && $metadata->getName() === ApiWorkspace::class) {
            $this->mapTenant($metadata, $event->getObjectManager()->getConnection());
        }
        if ($this->scopes && $metadata->getName() === ApiWorkspace::class) {
            $this->mapScope($metadata, $event->getObjectManager()->getConnection());
        }
        if ($this->historyActor && $metadata->getName() === ApiRequestHistory::class) {
            $this->mapHistoryActor($metadata, $event->getObjectManager()->getConnection());
        }
        if ($metadata->getName() === ApiFolder::class) {
            if (!$this->folders) {
                // Folders off: no table, no association (the schema stays exactly 1.13's).
                $metadata->isMappedSuperclass  = true;
                $metadata->associationMappings = [];

                return;
            }
            $this->mapFolderCreator($metadata, $event->getObjectManager()->getConnection());
            if ($this->scriptLevels) {
                $this->mapScripts($metadata);
            }
        }
        if (in_array($metadata->getName(), [ApiAssertion::class, ApiRun::class, ApiRunResult::class], true)) {
            if (!$this->runner) {
                // Runner off (1.27.0): no table, no association (the schema stays exactly 1.26's).
                $metadata->isMappedSuperclass  = true;
                $metadata->associationMappings = [];

                return;
            }
            if ($metadata->getName() === ApiRun::class) {
                // The actor id compares exactly (LQ rule), like the history's `executed_by`.
                $this->mapBinaryCollation($metadata, 'startedBy', $event->getObjectManager()->getConnection());
            }
        }
        if ($metadata->getName() === ApiScriptVariable::class) {
            if (!$this->scriptLevels) {
                // pm.globals / pm.collectionVariables (1.15) are stored only in sandbox mode: no table otherwise.
                $metadata->isMappedSuperclass  = true;
                $metadata->associationMappings = [];

                return;
            }
            $this->mapBinaryCollation($metadata, 'variableKey', $event->getObjectManager()->getConnection());
        }
        if ($this->scriptLevels && $metadata->getName() === ApiWorkspace::class) {
            $this->mapScripts($metadata);
        }
        if ($metadata->getName() === ApiEnvironmentVariable::class) {
            // 1.17 (audit UA-I3): `{{API_KEY}}` and `{{api_key}}` are two variables (VariableSyntax is case-sensitive),
            // so the key compares exactly on MySQL / MariaDB too and the (environment, key) unique key agrees.
            $this->mapBinaryCollation($metadata, 'variableKey', $event->getObjectManager()->getConnection());
        }
        if ($this->folders && $metadata->getName() === ApiEndpoint::class) {
            $this->mapEndpointFolder($metadata);
        }

        $this->applyPrefix($metadata);
    }

    /**
     * `nowo_api_studio.tenancy.enabled`: the workspace's tenant columns (1.17: binary NO PAD collation on MySQL /
     * MariaDB), and the slug unique per tenant instead of per instance. Without it the schema is exactly 1.10's.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapTenant(ClassMetadata $metadata, Connection $connection): void
    {
        if (!$metadata->hasField('tenantType')) {
            $metadata->mapField(['fieldName' => 'tenantType', 'columnName' => 'tenant_type', 'type' => Types::STRING, 'length' => 32, 'options' => ['default' => '']]);
            $metadata->mapField(['fieldName' => 'tenantId', 'columnName' => 'tenant_id', 'type' => Types::STRING, 'length' => 64, 'options' => ['default' => '']]);
        }
        // 1.17 (audit UA-L1): tenant ids compare exactly on MySQL / MariaDB too (`ACME` is not `acme`).
        $this->mapBinaryCollation($metadata, 'tenantType', $connection);
        $this->mapBinaryCollation($metadata, 'tenantId', $connection);

        /** @var array<string, mixed> $table */
        $table   = $metadata->table;
        $uniques = is_array($table['uniqueConstraints'] ?? null) ? $table['uniqueConstraints'] : [];
        unset($uniques['uniq_workspace_slug']);
        $uniques['uniq_workspace_tenant_slug'] = ['columns' => ['tenant_type', 'tenant_id', 'slug']];
        $indexes                               = is_array($table['indexes'] ?? null) ? $table['indexes'] : [];
        $indexes['idx_workspace_tenant']       = ['columns' => ['tenant_type', 'tenant_id']];
        $table['uniqueConstraints']            = $uniques;
        $table['indexes']                      = $indexes;
        $metadata->setPrimaryTable($table);
    }

    /**
     * `nowo_api_studio.scope.enabled` (1.17): the workspace's host scope (`host_scope`, `''` = tenant level, binary
     * NO PAD collation on MySQL / MariaDB: compared byte-exact), and the slug unique per (tenant,) scope instead of per
     * tenant / instance. Without it the schema is exactly 1.16's.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapScope(ClassMetadata $metadata, Connection $connection): void
    {
        if (!$metadata->hasField('hostScope')) {
            $metadata->mapField(['fieldName' => 'hostScope', 'columnName' => 'host_scope', 'type' => Types::STRING, 'length' => 128, 'options' => ['default' => '']]);
        }
        $this->mapBinaryCollation($metadata, 'hostScope', $connection);

        /** @var array<string, mixed> $table */
        $table   = $metadata->table;
        $uniques = is_array($table['uniqueConstraints'] ?? null) ? $table['uniqueConstraints'] : [];
        $indexes = is_array($table['indexes'] ?? null) ? $table['indexes'] : [];
        unset($uniques['uniq_workspace_slug'], $uniques['uniq_workspace_tenant_slug']);
        if ($this->tenancy) {
            $uniques['uniq_workspace_tenant_scope_slug'] = ['columns' => ['tenant_type', 'tenant_id', 'host_scope', 'slug']];
            $indexes['idx_workspace_tenant_scope']       = ['columns' => ['tenant_type', 'tenant_id', 'host_scope']];
        } else {
            $uniques['uniq_workspace_scope_slug'] = ['columns' => ['host_scope', 'slug']];
            $indexes['idx_workspace_scope']       = ['columns' => ['host_scope']];
        }
        $table['uniqueConstraints'] = $uniques;
        $table['indexes']           = $indexes;
        $metadata->setPrimaryTable($table);
    }

    /**
     * `nowo_api_studio.history.scope: user`: who executed each request (opaque actor id), and an index for the
     * per-user list of an endpoint. 1.24: the actor id compares exactly (binary NO PAD collation on MySQL / MariaDB,
     * audit LQ) and has its own index for the GDPR erasure and export (`idx_history_actor`). 1.30: the per-user index
     * starts with `executed_by` (`idx_history_actor_endpoint`), so the first index led by the `endpoint_id` foreign key
     * is its single-column one: MySQL 9.7 skips the child-side foreign key check when that first index is composite and
     * the row has NULL in a later column of it (up to 1.29, `idx_history_endpoint_actor (endpoint_id, executed_by,
     * executed_at)` and an anonymous run, `executed_by` NULL).
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapHistoryActor(ClassMetadata $metadata, Connection $connection): void
    {
        if (!$metadata->hasField('executedBy')) {
            $metadata->mapField(['fieldName' => 'executedBy', 'columnName' => 'executed_by', 'type' => Types::STRING, 'length' => 64, 'nullable' => true]);
        }
        $this->mapBinaryCollation($metadata, 'executedBy', $connection);

        /** @var array<string, mixed> $table */
        $table                                 = $metadata->table;
        $indexes                               = is_array($table['indexes'] ?? null) ? $table['indexes'] : [];
        $indexes['idx_history_actor_endpoint'] = ['columns' => ['executed_by', 'endpoint_id', 'executed_at']];
        $indexes['idx_history_actor']          = ['columns' => ['executed_by', 'id']];
        $table['indexes']                      = $indexes;
        $metadata->setPrimaryTable($table);
    }

    /**
     * `scripts.mode: sandbox` (1.15): workspace and folder scripts (`pre_request_script`, `post_request_script`).
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapScripts(ClassMetadata $metadata): void
    {
        foreach (['preRequestScript' => 'pre_request_script', 'postRequestScript' => 'post_request_script'] as $field => $column) {
            if (!$metadata->hasField($field)) {
                $metadata->mapField(['fieldName' => $field, 'columnName' => $column, 'type' => Types::TEXT, 'nullable' => true]);
            }
        }
    }

    /**
     * `nowo_api_studio.folders.enabled` (1.14): the endpoint's folder (`folder_id`, SET NULL when the folder goes).
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapEndpointFolder(ClassMetadata $metadata): void
    {
        if (!$metadata->hasAssociation('folder')) {
            $metadata->mapManyToOne([
                'fieldName'    => 'folder',
                'targetEntity' => ApiFolder::class,
                'joinColumns'  => [['name' => 'folder_id', 'referencedColumnName' => 'id', 'nullable' => true, 'onDelete' => 'SET NULL']],
            ]);
        }

        /** @var array<string, mixed> $table */
        $table                          = $metadata->table;
        $indexes                        = is_array($table['indexes'] ?? null) ? $table['indexes'] : [];
        $indexes['idx_endpoint_folder'] = ['columns' => ['folder_id']];
        $table['indexes']               = $indexes;
        $metadata->setPrimaryTable($table);
    }

    /**
     * Identifier columns compare exactly (audit LQ): `created_by` gets a binary NO PAD collation on MySQL
     * (`utf8mb4_0900_bin`) and MariaDB (`utf8mb4_nopad_bin`). PostgreSQL and SQLite compare exactly already.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function mapFolderCreator(ClassMetadata $metadata, Connection $connection): void
    {
        $this->mapBinaryCollation($metadata, 'createdBy', $connection);
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function mapBinaryCollation(ClassMetadata $metadata, string $field, Connection $connection): void
    {
        $collation = self::binaryCollation($connection);
        if ($collation === null || !$metadata->hasField($field)) {
            return;
        }

        $mapping              = $metadata->getFieldMapping($field);
        $options              = is_array($mapping->options) ? $mapping->options : [];
        $options['collation'] = $collation;
        $mapping->options     = $options;
    }

    /**
     * Binary NO PAD collation of the connection's platform, or null when it is not MySQL / MariaDB. The platform is
     * read from the configured server version (`serverVersion`, required for the collation), so building metadata
     * never needs a database connection.
     */
    public static function binaryCollation(Connection $connection): ?string
    {
        $params  = $connection->getParams();
        $version = $params['serverVersion'] ?? $params['primary']['serverVersion'] ?? null;
        if (is_string($version) && $version !== '') {
            // With a server version DBAL builds the platform without connecting.
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof MariaDBPlatform) {
                return 'utf8mb4_nopad_bin';
            }

            return $platform instanceof AbstractMySQLPlatform ? 'utf8mb4_0900_bin' : null;
        }

        // RJ-L7: without a server version MySQL and MariaDB cannot be told apart without connecting, and each refuses
        // the other's collation name: emit none (the PHP side compares creator ids with === anyway).
        return null;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function applyPrefix(ClassMetadata $metadata): void
    {
        // Runtime shape from Doctrine may be wider than ClassMetadata PHPDoc stubs.
        /** @var array<string, mixed> $table */
        $table         = $metadata->table;
        $table['name'] = $this->tablePrefix . $table['name'];

        if (isset($table['uniqueConstraints']) && is_array($table['uniqueConstraints'])) {
            $table['uniqueConstraints'] = $this->prefixNamedDefinitions($table['uniqueConstraints']);
        }

        if (isset($table['indexes']) && is_array($table['indexes'])) {
            $table['indexes'] = $this->prefixNamedDefinitions($table['indexes']);
        }

        $metadata->setPrimaryTable($table);

        // ORM 3 association mappings are objects: rename the join table in place (writing the array shape back
        // through ArrayAccess fails, JoinTableMapping::fromMappingArray() expects an array).
        foreach ($metadata->associationMappings as $mapping) {
            if ($mapping instanceof ManyToManyOwningSideMapping) {
                $mapping->joinTable->name = $this->tablePrefix . $mapping->joinTable->name;
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     *
     * @return array<string, array<string, mixed>>
     */
    private function prefixNamedDefinitions(array $definitions): array
    {
        $prefixed = [];
        foreach ($definitions as $name => $definition) {
            $prefixed[$this->tablePrefix . $name] = $definition;
        }

        return $prefixed;
    }
}
