<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\App;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function str_contains;

/**
 * Outbound answers of the "runner*" test kernels (1.27.0): `/xml` answers a SOAP-like XML document, `/fail` a 500,
 * anything else a JSON document. Nothing leaves the process.
 */
final class RunnerHttpResponses
{
    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/xml')) {
                return new MockResponse('<s:Envelope xmlns:s="urn:s"><s:Body><s:Code>7</s:Code></s:Body></s:Envelope>', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'text/xml']]);
            }
            if (str_contains($url, '/fail')) {
                return new MockResponse('{"error":"boom"}', ['http_code' => 500, 'response_headers' => ['Content-Type' => 'application/json']]);
            }

            return new MockResponse('{"id":7,"items":[1,2],"name":"Ana"}', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json', 'X-Request-Id' => 'r-1']]);
        });
    }
}
