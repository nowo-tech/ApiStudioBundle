<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use RuntimeException;

/**
 * A listener of {@see ApiServiceCreateCheckEvent}, {@see ApiRequestRunCheckEvent} or {@see ApiWorkspaceMoveCheckEvent}
 * refused the write, the run or the move (1.26.0, AS-LIMITS-1): nothing was written, sent or moved. The studio's pages and routes answer it themselves; a host
 * calling the seed API (`WorkspaceSeeder::seed()`) or `WorkspaceScopeMover::move()` gets it (rolled back). The server script runner does not
 * throw it: it catches it and hands the script `{error: 'pm.sendRequest: <message>'}` for that call.
 *
 * The message is fixed and client-safe; {@see $reason} is the listener's code.
 */
final class ApiStudioLimitDeniedException extends RuntimeException
{
    /** Refused by {@see ApiServiceCreateCheckEvent}. */
    public const CHECK_SERVICE_CREATE = 'service_create';

    /** Refused by {@see ApiRequestRunCheckEvent}. */
    public const CHECK_REQUEST_RUN = 'request_run';

    /** Refused by {@see ApiWorkspaceMoveCheckEvent}. */
    public const CHECK_WORKSPACE_MOVE = 'workspace_move';

    /** Translation key (domain NowoApiStudioBundle) of the message a refused service creation shows. */
    public const SERVICE_CREATE_MESSAGE_KEY = 'limit.service_create_denied';

    /** Translation key (domain NowoApiStudioBundle) of the message a refused run shows. */
    public const REQUEST_RUN_MESSAGE_KEY = 'limit.request_run_denied';

    /** Translation key (domain NowoApiStudioBundle) of the message a refused workspace move shows. */
    public const WORKSPACE_MOVE_MESSAGE_KEY = 'limit.workspace_move_denied';

    public function __construct(
        /** One of the `CHECK_*` constants. */
        public readonly string $check,
        /** The listener's code ({@see ApiServiceCreateCheckEvent::deny()}, {@see ApiRequestRunCheckEvent::deny()}). */
        public readonly string $reason,
    ) {
        parent::__construct(match ($check) {
            self::CHECK_REQUEST_RUN    => 'The request was not sent: a limit of the account was reached.',
            self::CHECK_WORKSPACE_MOVE => 'The workspace was not moved: a limit of the account was reached.',
            default                    => 'The service was not created: a limit of the account was reached.',
        });
    }

    /**
     * Translation key of the message to show for this refusal.
     */
    public function messageKey(): string
    {
        return match ($this->check) {
            self::CHECK_REQUEST_RUN    => self::REQUEST_RUN_MESSAGE_KEY,
            self::CHECK_WORKSPACE_MOVE => self::WORKSPACE_MOVE_MESSAGE_KEY,
            default                    => self::SERVICE_CREATE_MESSAGE_KEY,
        };
    }
}
