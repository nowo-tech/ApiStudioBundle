<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Nowo\ApiStudioBundle\Entity\ApiRunResult;
use Nowo\ApiStudioBundle\Enum\RunStatus;
use Nowo\ApiStudioBundle\Tests\Functional\App\TestFolderChecker;

use function array_map;
use function sprintf;

/**
 * 1.27.0 (spec 004 US2) with folders on and the host folder checker: a run of one folder, the folders the user may run in
 * the form, a hidden folder's requests left out of a service run, a folder that is viewable but not runnable skipped.
 */
final class RunFoldersTest extends RunnerTestCase
{
    protected static function kernelEnvironment(): string
    {
        return 'runner_folders';
    }

    public function testAFolderRunSendsOnlyThatFoldersRequests(): void
    {
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        self::assertSame(['', (string) $this->run['folder']], $crawler->filter('select[name="run_form[folder]"] option')->each(static fn ($o): string => (string) $o->attr('value')));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form(['run_form[folder]' => (string) $this->run['folder']]));
        self::assertResponseRedirects();

        $run = $this->lastRun();
        self::assertSame([RunStatus::Passed, 1, $this->run['folder'], 'Orders / Billing'], [$run->getStatus(), $run->getRequestCount(), $run->getFolderId(), $run->getTargetName()]);
        self::assertSame(['Get invoice'], array_map(static fn (ApiRunResult $r): string => $r->getEndpointName(), $this->results($run)));
    }

    public function testAHiddenFolderIsNeitherOfferedNorRun(): void
    {
        $this->checker()->hidden = [(int) $this->run['folder']];
        $crawler                 = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        self::assertCount(0, $crawler->filter('select[name="run_form[folder]"]'), 'no folder the user may run: no folder field');
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());

        $run = $this->lastRun();
        self::assertSame(['Get order', 'Broken'], array_map(static fn (ApiRunResult $r): string => $r->getEndpointName(), $this->results($run)), 'the hidden folder\'s request is not part of the run');
    }

    public function testAFolderThatMayNotBeRunIsSkipped(): void
    {
        $this->checker()->noRun = [(int) $this->run['folder']];
        $crawler                = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/run', $this->run['service'])));
        self::assertCount(0, $crawler->filter('select[name="run_form[folder]"]'));
        $this->client->submit($crawler->filter('form[name="run_form"]')->form());

        $run = $this->lastRun();
        // The service's own requests first, then each folder's.
        self::assertSame(['passed', 'failed', 'skipped'], array_map(static fn (ApiRunResult $r): string => $r->getOutcome(), $this->results($run)));
        self::assertSame(2, $run->getRequestCount(), 'a skipped request is not sent');
    }

    private function checker(): TestFolderChecker
    {
        $checker = self::getContainer()->get(TestFolderChecker::class);
        self::assertInstanceOf(TestFolderChecker::class, $checker);

        return $checker;
    }
}
