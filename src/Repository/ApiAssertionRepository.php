<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;

/**
 * @extends ServiceEntityRepository<ApiAssertion>
 */
class ApiAssertionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiAssertion::class);
    }

    /**
     * The endpoint's assertions in evaluation order (sort order, then id).
     *
     * @return list<ApiAssertion>
     */
    public function findByEndpoint(ApiEndpoint $endpoint, bool $enabledOnly = false): array
    {
        $builder = $this->createQueryBuilder('a')
            ->where('a.endpoint = :endpoint')->setParameter('endpoint', $endpoint)
            ->orderBy('a.sortOrder', 'ASC')->addOrderBy('a.id', 'ASC');
        if ($enabledOnly) {
            $builder->andWhere('a.enabled = true');
        }

        /** @var list<ApiAssertion> $assertions */
        $assertions = $builder->getQuery()->getResult();

        return $assertions;
    }

    public function countByEndpoint(ApiEndpoint $endpoint): int
    {
        return $this->count(['endpoint' => $endpoint]);
    }
}
