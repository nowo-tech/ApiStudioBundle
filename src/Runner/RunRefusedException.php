<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use RuntimeException;

/**
 * A run refused before anything was sent or written (1.27.0): `{@see self::NOTHING_TO_RUN}`,
 * `{@see self::TOO_MANY_REQUESTS}`, `{@see self::TOO_MANY_ITERATIONS}`, `{@see self::ENVIRONMENT}`,
 * `{@see self::DISABLED}` or (1.27.1) `{@see self::TOO_MANY_RUNNING}`. The reason is also the translation key suffix
 * (`run.refused.<code>`).
 */
final class RunRefusedException extends RuntimeException
{
    public const NOTHING_TO_RUN = 'nothing_to_run';

    public const TOO_MANY_REQUESTS = 'too_many_requests';

    public const TOO_MANY_ITERATIONS = 'too_many_iterations';

    public const ENVIRONMENT = 'environment';

    public const DISABLED = 'disabled';

    /** 1.27.1: the actor already has `runner.max_concurrent_runs` runs running in the workspace. */
    public const TOO_MANY_RUNNING = 'too_many_running';

    public function __construct(
        /** One of the constants. */
        public readonly string $reason,
    ) {
        parent::__construct('The run was refused: ' . $reason . '.');
    }
}
