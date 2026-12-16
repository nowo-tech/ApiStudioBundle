<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

use function array_map;
use function implode;
use function in_array;
use function preg_match;
use function preg_quote;

/**
 * Whether a unique violation was raised by a unique index of an entity that covers `slug` (1.29, shared by the slug
 * safety net of the forms and the import without a workspace): matched by the index name (MySQL, PostgreSQL, SQL
 * Server…) or, for SQLite, by its `table.column` list; never by the word "slug" alone. Stateless (worker-safe).
 *
 * @internal not a public API of the bundle (1.29)
 */
final class SlugIndexViolation
{
    /**
     * @param class-string $entityClass
     */
    public static function matches(EntityManagerInterface $manager, UniqueConstraintViolationException $violation, string $entityClass): bool
    {
        $metadata = $manager->getClassMetadata($entityClass);
        $table    = $metadata->getTableName();
        $message  = $violation->getMessage();
        foreach ($metadata->table['uniqueConstraints'] ?? [] as $name => $definition) {
            $columns = $definition['columns'] ?? [];
            if (!in_array('slug', $columns, true)) {
                continue;
            }

            if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote((string) $name, '/') . '(?![A-Za-z0-9_])/', $message) === 1) {
                return true;
            }

            $sqlite = implode(', ', array_map(static fn (string $column): string => $table . '.' . $column, $columns));
            if (preg_match('/UNIQUE constraint failed: ' . preg_quote($sqlite, '/') . '(?![A-Za-z0-9_.,])/', $message) === 1) {
                return true;
            }
        }

        return false;
    }
}
