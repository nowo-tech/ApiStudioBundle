<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiFolder;
use Nowo\ApiStudioBundle\Entity\ApiService;

/**
 * What a collection run sends (1.27.0, spec 004): a service, or one folder of it (its subfolders included), with an
 * optional environment of the same workspace, N iterations, and whether to stop at the first failure. The caller has
 * already authorised the run (`workspace.run` on the workspace; the studio pages also check the folder).
 */
final readonly class RunPlan
{
    public function __construct(
        public ApiService $service,
        public ?ApiFolder $folder = null,
        public ?ApiEnvironment $environment = null,
        public int $iterations = 1,
        public bool $bail = false,
        /** `ApiRun::SOURCE_UI` or `ApiRun::SOURCE_CLI`. */
        public string $source = 'ui',
        /** Opaque actor id of who runs it (history, `started_by`, events, host secrets); null in the CLI. */
        public ?string $actorId = null,
        /** Studio pages: apply the host folder checker per endpoint (hidden folders left out, read-only ones skipped). */
        public bool $checkFolders = false,
    ) {
    }
}
