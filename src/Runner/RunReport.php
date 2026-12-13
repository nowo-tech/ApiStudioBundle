<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Runner;

use DateTimeInterface;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;

use function count;
use function htmlspecialchars;
use function implode;
use function is_string;
use function number_format;
use function preg_replace;
use function sprintf;

use const DATE_ATOM;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * Run reports (1.27.0, spec 004 FR-TEST-004): a JSON document and a JUnit XML file, built from the stored run and its
 * results only (masked excerpts; a run stopped by the host's run check carries the listener's code, as the console's
 * 403 does). Stateless.
 */
final class RunReport
{
    /**
     * @param list<ApiRunResult> $results
     *
     * @return array<string, mixed>
     */
    public static function toArray(ApiRun $run, array $results): array
    {
        $rows = [];
        foreach ($results as $result) {
            $rows[] = [
                'sequence'        => $result->getSequence(),
                'iteration'       => $result->getIteration(),
                'endpoint_id'     => $result->getEndpointId(),
                'endpoint'        => $result->getEndpointName(),
                'method'          => $result->getMethod(),
                'outcome'         => $result->getOutcome(),
                'response_status' => $result->getResponseStatus(),
                'duration_ms'     => $result->getDurationMs(),
                'error'           => $result->getError(),
                'assertions'      => $result->getAssertions(),
            ];
        }

        return [
            'run' => [
                'id'                => $run->getId(),
                'workspace_id'      => $run->getWorkspace()->getId(),
                'service_id'        => $run->getService()?->getId(),
                'folder_id'         => $run->getFolderId(),
                'target'            => $run->getTargetName(),
                'environment'       => $run->getEnvironmentName(),
                'source'            => $run->getSource(),
                'status'            => $run->getStatus()->value,
                'denied_code'       => $run->getDeniedCode(),
                'iterations'        => $run->getIterations(),
                'requests'          => $run->getRequestCount(),
                'passed'            => $run->getPassedCount(),
                'failed'            => $run->getFailedCount(),
                'assertions_passed' => $run->getAssertionsPassed(),
                'assertions_failed' => $run->getAssertionsFailed(),
                'started_at'        => $run->getStartedAt()->format(DATE_ATOM),
                'finished_at'       => $run->getFinishedAt()?->format(DATE_ATOM),
            ],
            'results' => $rows,
        ];
    }

    /**
     * A JUnit XML report: one test suite (the run's target), one test case per request; a failed request is a
     * `<failure>` listing its failed assertions, a refused or skipped one is `<skipped>`.
     *
     * @param list<ApiRunResult> $results
     */
    public static function toJunit(ApiRun $run, array $results): string
    {
        $cases    = [];
        $failures = 0;
        $skipped  = 0;
        $time     = 0;
        foreach ($results as $result) {
            $time += $result->getDurationMs();
            $name = sprintf('[%d] %s %s', $result->getIteration(), $result->getMethod(), $result->getEndpointName());
            $body = '';
            if ($result->getOutcome() === ApiRunResult::OUTCOME_FAILED) {
                ++$failures;
                $body = sprintf('<failure message="%s">%s</failure>', self::xml(self::failureMessage($result)), self::xml(self::failureDetail($result)));
            } elseif ($result->getOutcome() !== ApiRunResult::OUTCOME_PASSED) {
                ++$skipped;
                $body = sprintf('<skipped message="%s"/>', self::xml($result->getOutcome()));
            }
            $cases[] = sprintf(
                '    <testcase name="%s" classname="%s" time="%s">%s</testcase>',
                self::xml($name),
                self::xml('api-studio.' . $run->getTargetName()),
                self::seconds($result->getDurationMs()),
                $body,
            );
        }

        return implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            sprintf('<testsuites name="%s" tests="%d" failures="%d" skipped="%d" time="%s">', self::xml('Api Studio run #' . $run->getId()), count($results), $failures, $skipped, self::seconds($time)),
            sprintf('  <testsuite name="%s" tests="%d" failures="%d" errors="0" skipped="%d" time="%s" timestamp="%s">', self::xml($run->getTargetName()), count($results), $failures, $skipped, self::seconds($time), self::xml($run->getStartedAt()->format(DateTimeInterface::ATOM))),
            ...$cases,
            '  </testsuite>',
            '</testsuites>',
            '',
        ]);
    }

    private static function failureMessage(ApiRunResult $result): string
    {
        $error = $result->getError();
        if (is_string($error) && $error !== '') {
            return $error;
        }

        return $result->getResponseStatus() === null ? 'No response.' : sprintf('HTTP %d', $result->getResponseStatus());
    }

    private static function failureDetail(ApiRunResult $result): string
    {
        $lines = [];
        foreach ($result->getAssertions() as $assertion) {
            if (($assertion['passed'] ?? false) === true) {
                continue;
            }
            $lines[] = sprintf(
                '%s %s %s: expected %s, actual %s%s',
                self::text($assertion['type'] ?? ''),
                self::text($assertion['target'] ?? ''),
                self::text($assertion['operator'] ?? ''),
                self::text($assertion['expected'] ?? '-'),
                self::text($assertion['actual'] ?? '-'),
                isset($assertion['error']) && is_string($assertion['error']) ? ' (' . $assertion['error'] . ')' : '',
            );
        }

        return implode("\n", $lines);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function seconds(int $milliseconds): string
    {
        return number_format($milliseconds / 1000, 3, '.', '');
    }

    /**
     * XML-escaped text without the characters XML 1.0 forbids.
     */
    private static function xml(string $value): string
    {
        $clean = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
