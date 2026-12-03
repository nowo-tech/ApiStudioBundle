<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use DOMDocument;
use InvalidArgumentException;
use JsonException;

use function json_decode;
use function strlen;

use const JSON_BIGINT_AS_STRING;
use const JSON_THROW_ON_ERROR;

/**
 * The response body of one evaluation, parsed at most once as JSON and once as XML (1.27.0). Lives for one
 * {@see AssertionEvaluator::evaluate()} call only.
 */
final class ParsedBody
{
    private JsonValue|ParseFailure|null $json = null;

    private DOMDocument|ParseFailure|null $xml = null;

    public function __construct(
        private readonly ?string $body,
    ) {
    }

    public function json(): JsonValue|ParseFailure
    {
        // @igor-ignore - per-evaluation object created with `new` (never a shared service): the parse of this body only.
        return $this->json ??= $this->parseJson();
    }

    public function xml(): DOMDocument|ParseFailure
    {
        // @igor-ignore - per-evaluation object created with `new` (never a shared service): the parse of this body only.
        return $this->xml ??= $this->parseXml();
    }

    private function parseJson(): JsonValue|ParseFailure
    {
        $body = (string) $this->body;
        if (strlen($body) > AssertionEvaluator::MAX_PARSE_BYTES) {
            return new ParseFailure('too_large');
        }
        try {
            return new JsonValue(json_decode($body, true, JsonSchemaCheck::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
        } catch (JsonException) {
            return new ParseFailure('not_json');
        }
    }

    private function parseXml(): DOMDocument|ParseFailure
    {
        $body = (string) $this->body;
        if (strlen($body) > AssertionEvaluator::MAX_PARSE_BYTES) {
            return new ParseFailure('too_large');
        }
        if (!XmlXPath::isAvailable()) {
            // Only without ext-dom.
            return new ParseFailure('not_xml'); // @codeCoverageIgnore
        }
        try {
            return XmlXPath::load($body);
        } catch (InvalidArgumentException $e) {
            return new ParseFailure($e->getMessage());
        }
    }
}
