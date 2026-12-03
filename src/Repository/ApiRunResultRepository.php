<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ApiStudioBundle\Entity\ApiRun;
use Nowo\ApiStudioBundle\Entity\ApiRunResult;

/**
 * @extends ServiceEntityRepository<ApiRunResult>
 */
class ApiRunResultRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiRunResult::class);
    }

    /**
     * The run's results in the order they were sent.
     *
     * @return list<ApiRunResult>
     */
    public function findByRun(ApiRun $run): array
    {
        /** @var list<ApiRunResult> $results */
        $results = $this->createQueryBuilder('r')
            ->where('r.run = :run')->setParameter('run', $run)
            ->orderBy('r.sequence', 'ASC')
            ->getQuery()->getResult();

        return $results;
    }
}
