<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;

use function max;

/**
 * @extends ServiceEntityRepository<ApiRun>
 */
class ApiRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiRun::class);
    }

    /**
     * A page of the workspace's runs, newest first; `$startedBy` narrows to one actor's runs (`history.scope: user`
     * without `history.view_all`).
     *
     * @param bool $onlyActor true: only the runs of `$startedBy` (a null actor sees none)
     *
     * @return list<ApiRun>
     */
    public function findPage(ApiWorkspace $workspace, bool $onlyActor, ?string $startedBy, int $page, int $pageSize): array
    {
        $builder = $this->workspaceRuns($workspace, $onlyActor, $startedBy)
            ->orderBy('r.startedAt', 'DESC')->addOrderBy('r.id', 'DESC')
            ->setFirstResult((max(1, $page) - 1) * $pageSize)
            ->setMaxResults($pageSize);

        /** @var list<ApiRun> $runs */
        $runs = $builder->getQuery()->getResult();

        return $runs;
    }

    public function countRuns(ApiWorkspace $workspace, bool $onlyActor, ?string $startedBy): int
    {
        $count = $this->workspaceRuns($workspace, $onlyActor, $startedBy)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();

        return (int) $count;
    }

    private function workspaceRuns(ApiWorkspace $workspace, bool $onlyActor, ?string $startedBy): QueryBuilder
    {
        $builder = $this->createQueryBuilder('r')->where('r.workspace = :workspace')->setParameter('workspace', $workspace);
        if ($onlyActor && $startedBy === null) {
            // An anonymous user owns no run.
            $builder->andWhere('1 = 0');
        } elseif ($onlyActor) {
            $builder->andWhere('r.startedBy = :actor')->setParameter('actor', $startedBy);
        }

        return $builder;
    }
}
