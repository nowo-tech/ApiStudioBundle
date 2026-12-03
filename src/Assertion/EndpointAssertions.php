<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Repository\ApiAssertionRepository;

/**
 * The enabled assertions of an endpoint evaluated on an answer (1.27.0), for the console's execute route and the
 * collection runner. Null when `runner.enabled` is off (the table is not mapped) or the endpoint has no assertion.
 * Stateless (worker-safe).
 */
final readonly class EndpointAssertions
{
    public function __construct(
        private ApiAssertionRepository $repository,
        private AssertionEvaluator $evaluator,
        private bool $enabled = false,
    ) {
    }

    /**
     * @param list<string> $secretValues
     *
     * @return list<array<string, mixed>>|null
     */
    public function evaluateFor(ApiEndpoint $endpoint, AssertionResponse $response, array $secretValues = []): ?array
    {
        if (!$this->enabled || $endpoint->getId() === null) {
            return null;
        }
        $assertions = $this->repository->findByEndpoint($endpoint, true);

        return $assertions === [] ? null : $this->evaluator->evaluate($assertions, $response, $secretValues);
    }
}
