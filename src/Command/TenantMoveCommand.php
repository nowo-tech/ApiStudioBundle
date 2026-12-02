<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Command;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioWriteUnit;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMovedEvent;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenantContext;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function ctype_digit;
use function is_string;
use function sprintf;

/**
 * Moves a workspace (with everything under it) to another tenant: CLI only, never from the UI. Refused when the
 * destination tenant already has the workspace's slug, or when a listener of ApiWorkspaceMoveCheckEvent refuses it
 * (1.26.0, asked inside the move's write unit). `--dry-run` reports without writing and asks nothing.
 */
#[AsCommand(
    name: 'nowo:api-studio:tenant:move',
    description: 'Move a workspace to another tenant (tenancy on)',
)]
final class TenantMoveCommand extends Command
{
    use TenantCommandTrait;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly ApiStudioTenantContext $tenantContext,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        /** 1.26.0 (Beacon Q3): ApiWorkspaceMoveCheckEvent inside the move's write unit; null = no check. */
        private readonly ?ApiStudioLimitGuard $limits = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('workspace', InputArgument::REQUIRED, 'Workspace id')
            ->addOption('to-type', null, InputOption::VALUE_REQUIRED, 'Destination tenant type (empty with --to-id empty: instance tenant)', '')
            ->addOption('to-id', null, InputOption::VALUE_REQUIRED, 'Destination tenant id', '')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would happen without writing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $manager = $this->tenantManager();
        $id      = $input->getArgument('workspace');
        if (!is_string($id) || !ctype_digit($id)) {
            throw new InvalidArgumentException('The workspace argument must be a numeric id.');
        }

        $workspace = $manager->find(ApiWorkspace::class, (int) $id);
        if (!$workspace instanceof ApiWorkspace) {
            throw new RuntimeException(sprintf('Workspace %s not found.', $id));
        }

        $from = $workspace->getTenant();
        $to   = new ApiStudioTenant((string) $input->getOption('to-type'), (string) $input->getOption('to-id'));
        if ($from->equals($to)) {
            $io->note('The workspace already belongs to that tenant.');

            return Command::SUCCESS;
        }

        /** @var list<array{type: string, id: string, slug: string}> $candidates */
        $candidates = $manager->createQueryBuilder()
            ->select('w.tenantType AS type', 'w.tenantId AS id', 'w.slug AS slug')
            ->from(ApiWorkspace::class, 'w')
            // Not the workspace itself (audit ZHO-I1: moved there meanwhile, it is not a collision; the unit sees it).
            ->where('w.tenantType = :type AND w.tenantId = :id AND w.slug = :slug AND w.id <> :workspace')
            ->setParameter('workspace', (int) $workspace->getId())
            ->setParameter('type', $to->type)
            ->setParameter('id', $to->id)
            ->setParameter('slug', $workspace->getSlug())
            ->getQuery()
            ->getScalarResult();
        // Exact-key rule (audit UA2-2): a look-alike tenant ("ACME" for "acme") is not the destination.
        $taken = array_filter($candidates, static fn (array $row): bool => $row['type'] === $to->type && $row['id'] === $to->id && $row['slug'] === $workspace->getSlug());
        if ($taken !== []) {
            $io->error(sprintf('The destination tenant already has a workspace with the slug "%s": rename one of them first.', $workspace->getSlug()));

            return Command::FAILURE;
        }

        $summary = sprintf('Workspace %d "%s": "%s" → "%s".', (int) $workspace->getId(), $workspace->getSlug(), $from->key(), $to->key());
        if ($input->getOption('dry-run') === true) {
            $io->note('Dry run. ' . $summary);

            return Command::SUCCESS;
        }

        // 1.26.0 (Beacon Q3): one write unit — the workspace row locked, ApiWorkspaceMoveCheckEvent asked (its
        // serviceCount() locks the destination tenant until the commit), then the move.
        try {
            $from = ApiStudioWriteUnit::run($manager, function () use ($manager, $workspace, $to): ?ApiStudioTenant {
                // Audit ZHO-I1: the entity refilled from the locked row, so a move that committed since the find
                // above is seen here (and the event carries the tenant the workspace really leaves).
                $manager->refresh($workspace, LockMode::PESSIMISTIC_WRITE);
                $from = $workspace->getTenant();
                if ($from->equals($to)) {
                    return null;
                }

                $this->limits?->checkWorkspaceMove($workspace, $to, $workspace->getScope()?->value, ApiWorkspaceMoveCheckEvent::SOURCE_TENANT_MOVE, $manager);
                // DQL UPDATE: an entity refuses to change tenant (ApiWorkspace::assignTenant()).
                $manager->createQueryBuilder()
                    ->update(ApiWorkspace::class, 'w')
                    ->set('w.tenantType', ':type')
                    ->set('w.tenantId', ':id')
                    ->where('w.id = :workspace')
                    ->setParameter('type', $to->type)
                    ->setParameter('id', $to->id)
                    ->setParameter('workspace', (int) $workspace->getId())
                    ->getQuery()
                    ->execute();

                return $from;
            }, $this->limits?->asksChecks() === true);
        } catch (UniqueConstraintViolationException) {
            // The database's own key is the last word (audit UA3-2): a look-alike tenant it compares equal already has the slug.
            $io->error(sprintf('The destination tenant already has a workspace with the slug "%s": rename one of them first.', $workspace->getSlug()));

            return Command::FAILURE;
        } catch (ApiStudioLimitDeniedException $denied) {
            $io->error(sprintf('%s (%s) Nothing was moved.', $denied->getMessage(), $denied->reason));

            return Command::FAILURE;
        }
        if (!$from instanceof ApiStudioTenant) {
            $io->note('The workspace already belongs to that tenant.');

            return Command::SUCCESS;
        }
        $manager->refresh($workspace);

        $this->eventDispatcher?->dispatch(new ApiWorkspaceMovedEvent((int) $workspace->getId(), $from, $to));
        $io->success(sprintf('Workspace %d "%s": "%s" → "%s".', (int) $workspace->getId(), $workspace->getSlug(), $from->key(), $to->key()));

        return Command::SUCCESS;
    }
}
