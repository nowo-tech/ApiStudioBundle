<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use Nowo\ApiStudioBundle\Model\ApiExecutionResult;
use Nowo\ApiStudioBundle\Service\RecordedExecution;

/**
 * The masked answer assertions are evaluated on (1.27.0): the headers and the body as the history stores them, never
 * the raw ones, so no excerpt of a report can carry a secret value.
 */
final readonly class AssertionResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public ?int $status,
        public array $headers,
        public ?string $body,
        public int $durationMs,
        /** Nothing was answered (transport error, refused URL, unreadable secret): every assertion fails. */
        public bool $answered = true,
    ) {
    }

    public static function fromRecorded(ApiExecutionResult $result, RecordedExecution $recorded): self
    {
        return new self($result->responseStatus, $recorded->responseHeaders, $recorded->responseBody, $result->durationMs, $result->responseStatus !== null);
    }

    /**
     * The value of a header, matched case-insensitively (null when absent).
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
