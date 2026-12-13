<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service;

use Nowo\ApiStudioBundle\Event\ApiRequestExecutedEvent;
use Nowo\ApiStudioBundle\Model\ApiExecutionResult;

/**
 * What {@see ExecutionRecorder::record()} wrote and the masked answer (1.27.0).
 */
final readonly class RecordedExecution
{
    /**
     * @param array<string, mixed> $data {@see ApiExecutionResult::toArray()} with every
     *                                   secret value masked
     * @param array<string, string> $responseHeaders the response headers as the history stores them (sensitive
     *                                               names and secret values masked)
     */
    public function __construct(
        public ?int $historyId,
        public ?string $errorMessage,
        /** The request host for {@see ApiRequestExecutedEvent} (null when it carries a host secret). */
        public ?string $host,
        public array $data,
        public array $responseHeaders = [],
        /** The response body as the history stores it (secret values masked). */
        public ?string $responseBody = null,
    ) {
    }
}
