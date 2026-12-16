<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use RuntimeException;

/**
 * Every slug {@see NewWorkspaceImportUnit::freeSlug()} may pick for a new workspace (the name's slug and its `_2` …
 * `_<n>` suffixes up to {@see NewWorkspaceImportUnit::MAX_SLUG_CANDIDATES}) is taken in the tenant and scope (1.29).
 * Nothing was written and the same request would be refused again: the page answers 422 (rename the document's title
 * or clean up workspaces), never a retryable conflict. Client-safe constant message.
 *
 * @internal raised by {@see NewWorkspaceImportUnit} only (1.29)
 */
final class WorkspaceSlugExhaustedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Every slug for a workspace with this name is taken.');
    }
}
