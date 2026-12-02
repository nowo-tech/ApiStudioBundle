<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Support;

use Closure;
use LogicException;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;

use function count;

/**
 * Listener of the 1.26.0 limit check events for tests: records each event (and what `$probe` returns at that moment)
 * and denies with {@see $deny} when set, or only the {@see $denyCall}-th call (1-based) when that is set.
 */
final class LimitCheckRecorder
{
    public ?string $deny = null;

    public ?int $denyCall = null;

    /** @var list<ApiRequestRunCheckEvent|ApiServiceCreateCheckEvent> */
    private array $checks = [];

    /** @var list<mixed> */
    private array $probes = [];

    /**
     * @param (Closure(): mixed)|null $probe
     */
    public function __construct(
        private readonly ?Closure $probe = null,
    ) {
    }

    public function __invoke(ApiServiceCreateCheckEvent|ApiRequestRunCheckEvent $event): void
    {
        $this->checks[] = $event;
        $this->probes[] = $this->probe instanceof Closure ? ($this->probe)() : null;
        if ($this->denyCall === count($this->checks)) {
            $event->deny('runs_exhausted');
        } elseif ($this->deny !== null) {
            $event->deny($this->deny);
        }
    }

    public function count(): int
    {
        return count($this->checks);
    }

    public function serviceCheck(int $index): ApiServiceCreateCheckEvent
    {
        $event = $this->checks[$index];
        if (!$event instanceof ApiServiceCreateCheckEvent) {
            throw new LogicException('Not a service create check.');
        }

        return $event;
    }

    public function runCheck(int $index): ApiRequestRunCheckEvent
    {
        $event = $this->checks[$index];
        if (!$event instanceof ApiRequestRunCheckEvent) {
            throw new LogicException('Not a run check.');
        }

        return $event;
    }

    public function probe(int $index): mixed
    {
        return $this->probes[$index];
    }
}
