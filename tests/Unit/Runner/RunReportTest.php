<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Runner;

use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Runner\RunReport;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 1.27.0 (spec 004 FR-TEST-004): the JSON and JUnit reports of a stored run, escaping included.
 */
final class RunReportTest extends TestCase
{
    public function testJunitListsTheFailedAssertionsOfAFailedRequest(): void
    {
        $run = (new ApiRun(new ApiWorkspace('Runs', 'runs'), 'Orders / <Billing>', ApiRun::SOURCE_UI, 1))->setEnvironment(4, 'Prod ' . str_repeat('x', 200));
        $run->finish(RunStatus::Failed, 3, 1, 2, 1, 1);
        $failed = (new ApiRunResult($run, 1, 1, 7, 'Get "order"', 'GET', ApiRunResult::OUTCOME_FAILED, [
            ['type' => 'status', 'target' => '', 'operator' => 'equals', 'expected' => '200', 'actual' => '500', 'passed' => false],
            ['type' => 'json_path', 'target' => '$.id', 'operator' => 'exists', 'passed' => false, 'error' => 'no_match'],
            ['type' => 'header', 'target' => 'X-Id', 'operator' => 'exists', 'passed' => true],
            ['type' => 7, 'passed' => false, 'error' => 3],
        ]))->setResponse(500, 1500, null, 12);
        $noResponse = (new ApiRunResult($run, 2, 1, 8, 'Down', 'POST', ApiRunResult::OUTCOME_FAILED))->setResponse(null, 0, null, null);
        $error      = (new ApiRunResult($run, 3, 1, 9, "Bad\x01", 'GET', ApiRunResult::OUTCOME_FAILED))->setResponse(null, 10, 'The URL is not allowed.', null);
        $skipped    = new ApiRunResult($run, 4, 1, 10, 'Hidden', 'GET', ApiRunResult::OUTCOME_SKIPPED);

        $xml = RunReport::toJunit($run, [$failed, $noResponse, $error, $skipped]);

        self::assertStringContainsString('tests="4" failures="3" skipped="1" time="1.510"', $xml);
        self::assertStringContainsString('<testcase name="[1] GET Get &quot;order&quot;" classname="api-studio.Orders / &lt;Billing&gt;" time="1.500"><failure message="HTTP 500">status  equals: expected 200, actual 500' . "\n" . 'json_path $.id exists: expected -, actual - (no_match)' . "\n" . '  : expected -, actual -</failure></testcase>', $xml);
        self::assertStringContainsString('<failure message="No response."></failure>', $xml);
        self::assertStringContainsString('name="[1] GET Bad" classname="api-studio.Orders / &lt;Billing&gt;" time="0.010"><failure message="The URL is not allowed.">', $xml);
        self::assertStringContainsString('<skipped message="skipped"/>', $xml);

        $json = RunReport::toArray($run, [$failed])['run'];
        self::assertIsArray($json);
        self::assertSame(['failed', 'Prod ' . str_repeat('x', 123), 4, 12], [$json['status'], $json['environment'], $run->getEnvironmentId(), $failed->getHistoryId()]);
        self::assertSame($run, $failed->getRun());
        self::assertNull($failed->getId());
        self::assertTrue(RunStatus::Failed->isFinished());
        self::assertFalse(RunStatus::Running->isFinished());
    }
}
