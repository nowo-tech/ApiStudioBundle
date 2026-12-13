<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiRequestHistory;
use Nowo\ApiStudioBundle\Enum\AuthType;
use Nowo\ApiStudioBundle\Model\ApiExecutionResult;

use function is_string;
use function mb_substr;
use function parse_url;
use function strtolower;

use const PHP_URL_HOST;

/**
 * What every sender of {@see RequestExecutor} does with a result (1.27.0, extracted from the console's execute route
 * so the collection runner records exactly the same way): the history row with the secret values masked in the URL,
 * headers, bodies and the transport error, and the masked answer for the caller (browser, run report, assertions).
 * Stateless (worker-safe): the history row is detached after its flush.
 */
final readonly class ExecutionRecorder
{
    public function __construct(
        private HistorySanitizer $sanitizer,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Header/query names carrying the service credential and the values of secret environment variables, so they can
     * be redacted from the persisted history (URL, headers and body). A value sent in the payload for a secret variable
     * is treated as secret too.
     *
     * @param array<string, string> $variableOverrides
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function redactionHints(ApiEndpoint $endpoint, ?ApiEnvironment $environment, array $variableOverrides = []): array
    {
        $names   = [];
        $service = $endpoint->getService();
        $auth    = $service !== null ? FolderInheritanceResolver::auth($service, $endpoint) : null;
        if ($auth !== null && $auth['type'] === AuthType::ApiKey) {
            // Same default as RequestExecutor::applyApiKeyAuth(); the name is also redacted if it appears in the query.
            $names[] = (string) ($auth['config']['header'] ?? 'X-Api-Key');
        }

        $secrets = [];
        if ($environment instanceof ApiEnvironment) {
            foreach ($environment->getVariables() as $variable) {
                if (!$variable->isSecret()) {
                    continue;
                }
                if ($variable->getValue() !== '') {
                    $secrets[] = $variable->getValue();
                }
                $override = $variableOverrides[$variable->getVariableKey()] ?? '';
                if ($override !== '') {
                    $secrets[] = $override;
                }
            }
        }

        return [$names, $secrets];
    }

    /**
     * Writes the history row of `$result` and returns the masked answer.
     *
     * @param list<string> $authNames header / query names of the credential
     * @param list<string> $secretValues every secret value of this execution (stored and host secrets, their forms)
     * @param list<string> $hostSecretValues the host secrets only (the event's host is dropped when it carries one)
     * @param string|null $executedBy the actor recorded on the row (`history.scope: user`); null = none
     */
    public function record(ApiEndpoint $endpoint, ?ApiEnvironment $environment, ApiExecutionResult $result, array $authNames, array $secretValues, array $hostSecretValues, ?string $executedBy): RecordedExecution
    {
        // QE-A-M1 (1.12.4): transport errors quote the full request URL, secret query values and path segments included
        // (stored and host secrets).
        $errorMessage = $this->sanitizer->maskValues($result->errorMessage, $secretValues);

        $history = new ApiRequestHistory();
        $history->setEndpoint($endpoint);
        if ($executedBy !== null) {
            $history->setExecutedBy($executedBy);
        }
        $history->setEnvironment($environment);
        // request_url is VARCHAR(2048): truncate instead of losing the history row (and the response) to a DB error.
        $history->setRequestUrl(mb_substr($this->sanitizer->sanitizeUrl($result->requestUrl, $authNames, $secretValues), 0, 2048));
        $history->setRequestMethod($result->requestMethod);
        $history->setRequestHeaders($this->sanitizer->sanitizeHeaders($result->requestHeaders, $authNames, $secretValues));
        $history->setRequestBody($this->sanitizer->sanitizeBody($result->requestBody, $secretValues));
        $history->setResponseStatus($result->responseStatus);
        // Upstreams may echo credentials (httpbin, error pages, token responses): mask the secret values there too.
        $responseHeaders = $this->sanitizer->sanitizeHeaders($result->responseHeaders, [], $secretValues);
        $responseBody    = $this->sanitizer->sanitizeBody($result->responseBody, $secretValues);
        $history->setResponseHeaders($responseHeaders);
        $history->setResponseBody($responseBody);
        $history->setDurationMs($result->durationMs);
        $history->setSuccess($result->success);
        $history->setErrorMessage($errorMessage);

        $this->entityManager->persist($history);
        $this->entityManager->flush();
        $historyId = $history->getId();
        $this->entityManager->detach($history);

        // 1.12: the event's host only (no path, query, headers, bodies or variable values: they may carry secrets).
        $host = parse_url($result->requestUrl, PHP_URL_HOST);
        if (is_string($host) && $this->sanitizer->maskValues($host, $hostSecretValues) !== $host) {
            $host = null;
        }

        // The caller never gets secret values back either (resolved Authorization header, echoed tokens).
        $data                  = $result->toArray();
        $data['error_message'] = $errorMessage;
        if ($secretValues !== []) {
            $data['request_url']      = $this->sanitizer->sanitizeUrl($result->requestUrl, [], $secretValues);
            $data['request_headers']  = $this->sanitizer->sanitizeHeaders($result->requestHeaders, [], $secretValues);
            $data['request_body']     = $this->sanitizer->sanitizeBody($result->requestBody, $secretValues);
            $data['response_headers'] = $this->sanitizer->sanitizeHeaders($result->responseHeaders, [], $secretValues);
            $data['response_body']    = $this->sanitizer->sanitizeBody($result->responseBody, $secretValues);
        }

        return new RecordedExecution($historyId, $errorMessage, is_string($host) && $host !== '' ? strtolower($host) : null, $data, $responseHeaders, $responseBody);
    }
}
