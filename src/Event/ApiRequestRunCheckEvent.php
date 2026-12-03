<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use Nowo\ApiStudioBundle\Script\Runner\ScriptRunTarget;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asked before the studio sends a request (1.26.0, AS-LIMITS-1), so a host enforces its plan limits (e.g. runs per
 * month) on every sender instead of a list of routes: the request console (`execute`), the browser `pm.sendRequest` of
 * sandboxed scripts (`script_send_request`) and the server script runner's `pm.sendRequest` (when the run carries a
 * {@see ScriptRunTarget}) and, since 1.27.0, every request of a collection run (`collection_run`). Dispatched (by class name) after the request was authorised and validated, right before
 * anything is resolved or sent. {@see deny()} refuses the run: nothing is sent and no history row is written; the JSON
 * routes answer 403 `{error, code}` (`error`: the bundle's translated message, `code`: the reason), the server runner
 * hands the script an error. No listener: no limit.
 *
 * Ids and scalars only (REQ-ARCH-001 rules 3 and 4): never a URL, header, body or variable value.
 */
final class ApiRequestRunCheckEvent extends Event
{
    use LimitCheckDenialTrait;

    /** Longest reason code. */
    public const MAX_REASON_LENGTH = 64;

    /** The request console (route `nowo_api_studio_execute`). */
    public const SOURCE_CONSOLE = 'console';

    /** `pm.sendRequest` of a sandboxed script in the browser (route `nowo_api_studio_script_send_request`). */
    public const SOURCE_SCRIPT = 'script';

    /** `pm.sendRequest` of a script run by the server runner (`ProcessScriptRunner`). */
    public const SOURCE_SERVER_SCRIPT = 'server_script';

    /** 1.27.0: a request of a collection run (studio run pages and `nowo:api-studio:run`), asked once per request. */
    public const SOURCE_COLLECTION_RUN = 'collection_run';

    public function __construct(
        public readonly int $endpointId,
        public readonly ?int $serviceId,
        public readonly ?int $workspaceId,
        public readonly ApiStudioTenant $tenant,
        /** Opaque actor id (`history.actor_resolver`, else `u:` + identifier); null when anonymous or unknown. */
        public readonly ?string $actorId,
        /** One of the `SOURCE_*` constants. */
        public readonly string $source,
    ) {
    }
}
