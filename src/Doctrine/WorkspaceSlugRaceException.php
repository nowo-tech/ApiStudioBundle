<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Doctrine;

use RuntimeException;
use Throwable;

/**
 * The slug {@see NewWorkspaceImportUnit} picked for a new workspace was taken by another writer between the read and the
 * insert (the unique index refused it, 1.29). Nothing was committed and the same request can succeed (a new slug is
 * picked), so the page answers a lock conflict (409 + `CONFLICT_001`). Client-safe constant message.
 *
 * @internal raised by {@see NewWorkspaceImportUnit} only (1.29)
 */
final class WorkspaceSlugRaceException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Another request created a workspace with the same slug meanwhile.', 0, $previous);
    }
}
