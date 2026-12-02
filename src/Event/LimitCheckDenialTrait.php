<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Event;

use InvalidArgumentException;

use function preg_match;

/**
 * `deny()` of the limit check events (1.26.0, AS-LIMITS-1): {@see ApiServiceCreateCheckEvent} and
 * {@see ApiRequestRunCheckEvent}. The reason is a short machine code; the studio shows its own translated message.
 */
trait LimitCheckDenialTrait
{
    private ?string $reason = null;

    /**
     * Refuses the write or the run. `$reason` is a short machine code (`[a-z0-9_.-]`, at most 64 characters, e.g.
     * `plan_limit`) for your logs and the `code` of JSON answers; pages and dialogs show the bundle's own translated
     * message, never the code. Stops the propagation: later listeners are not asked.
     *
     * @throws InvalidArgumentException for an invalid code
     */
    public function deny(string $reason = 'denied'): void
    {
        if (preg_match('/^[a-z0-9_.-]{1,' . self::MAX_REASON_LENGTH . '}$/D', $reason) !== 1) {
            throw new InvalidArgumentException('The refusal reason must be a short code ([a-z0-9_.-], 1 to 64 characters).');
        }

        // @igor-ignore - Per-dispatch event object; not shared worker state.
        $this->reason = $reason;
        $this->stopPropagation();
    }

    public function isDenied(): bool
    {
        return $this->reason !== null;
    }

    /**
     * The refusal code, or null when allowed.
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }
}
