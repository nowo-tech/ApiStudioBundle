<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Command;

use Nowo\ApiStudioBundle\Runner\RunRetention;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_string;
use function preg_match;
use function sprintf;

use const DATE_ATOM;

/**
 * 1.27.0: deletes the collection runs (and their results) started before `nowo_api_studio.runner.retention_days`
 * (default 30; 0 = keep forever), in batches, each its own short transaction ({@see RunRetention}). Safe in cron,
 * repeated or run twice at once. `--dry-run` only counts.
 */
#[AsCommand(
    name: 'nowo:api-studio:runs:purge',
    description: 'Delete the collection runs older than the retention (runner.retention_days)',
)]
final class RunPurgeCommand extends Command
{
    public function __construct(
        private readonly RunRetention $retention,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the runs that would be deleted; delete nothing')
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Stop after this many batches (default: until done)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->retention->isEnabled()) {
            $io->note('Collection runs are not enabled (nowo_api_studio.runner.enabled: false): nothing to purge.');

            return Command::SUCCESS;
        }
        $cutoff = $this->retention->cutoff();
        if ($cutoff === null) {
            $io->note('Run retention is disabled (nowo_api_studio.runner.retention_days: 0): nothing to purge.');

            return Command::SUCCESS;
        }

        $max = $input->getOption('max-batches');
        if ($max !== null && (!is_string($max) || preg_match('/^[1-9]\d{0,5}$/D', $max) !== 1)) {
            $io->error('--max-batches must be a positive integer.');

            return Command::INVALID;
        }

        if ($input->getOption('dry-run') === true) {
            $io->success(sprintf('%d run(s) started before %s would be deleted.', $this->retention->expiredRuns(), $cutoff->format(DATE_ATOM)));

            return Command::SUCCESS;
        }

        $result = $this->retention->purge($max === null ? null : (int) $max);
        $io->success(sprintf('Deleted %d run(s) started before %s in %d batch(es).', $result['deleted'], $cutoff->format(DATE_ATOM), $result['batches']));
        if (!$result['complete']) {
            $io->note('Older runs remain (--max-batches reached): run the command again.');
        }

        return Command::SUCCESS;
    }
}
