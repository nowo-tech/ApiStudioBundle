<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

use DOMDocument;
use DOMElement;
use DOMNameSpaceNode;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use InvalidArgumentException;
use LengthException;

use function extension_loaded;
use function is_bool;
use function is_float;
use function is_string;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function preg_match;
use function strlen;

use const LIBXML_NONET;

/**
 * XPath 1.0 over an XML / SOAP response (1.27.0, spec 004 FR-TEST-002), XXE-safe:
 *
 * - a document with a DOCTYPE is refused before parsing (no DTD, no entity of any kind is ever loaded or expanded);
 * - parsed with `LIBXML_NONET` and without `LIBXML_NOENT` / `LIBXML_DTDLOAD` / `LIBXML_PARSEHUGE` (libxml's own depth
 *   and size limits stay on);
 * - no PHP function is registered on the XPath object (no `php:function`);
 * - the namespaces declared on the root element are registered under their prefixes (`soap:Envelope`), anything else
 *   is reached with `local-name()`.
 *
 * Expressions of at most {@see self::MAX_LENGTH} characters; at most {@see self::MAX_NODES} nodes are read. Needs
 * ext-dom. Stateless.
 */
final class XmlXPath
{
    public const MAX_LENGTH = 512;

    public const MAX_NODES = 10_000;

    public static function isAvailable(): bool
    {
        return extension_loaded('dom');
    }

    /**
     * Whether `$expression` compiles (checked on an empty document).
     */
    public static function isValid(string $expression): bool
    {
        if (!self::isAvailable() || $expression === '' || strlen($expression) > self::MAX_LENGTH) {
            return false;
        }

        try {
            self::evaluate(self::load('<r/>'), $expression, true);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Parses `$xml` (XXE-safe).
     *
     * @throws InvalidArgumentException when it is not well-formed XML or carries a DOCTYPE
     */
    public static function load(string $xml): DOMDocument
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            throw new InvalidArgumentException('dtd_refused');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $loaded   = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || !$document->documentElement instanceof DOMElement) {
            throw new InvalidArgumentException('not_xml');
        }

        return $document;
    }

    /**
     * The string values `$expression` selects (a node set: each node's text; a number, string or boolean result: that
     * value as text).
     *
     * @throws InvalidArgumentException when the expression does not compile
     * @throws LengthException when it selects more than {@see self::MAX_NODES} nodes
     *
     * @return list<string>
     */
    public static function evaluate(DOMDocument $document, string $expression, bool $anyPrefix = false): array
    {
        if ($expression === '' || strlen($expression) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('invalid_expression');
        }

        $xpath = new DOMXPath($document);
        $root  = $document->documentElement;
        if ($root instanceof DOMElement) {
            $namespaces = $xpath->query('namespace::*', $root);
            foreach ($namespaces instanceof DOMNodeList ? $namespaces : [] as $namespace) {
                if ($namespace instanceof DOMNameSpaceNode && $namespace->prefix !== '' && $namespace->prefix !== 'xml' && is_string($namespace->namespaceURI)) {
                    $xpath->registerNamespace($namespace->prefix, $namespace->namespaceURI);
                }
            }
        }

        if ($anyPrefix) {
            // Validation without the answer: every prefix the expression uses is declared (any URI), so only the
            // syntax is checked.
            preg_match_all('/([A-Za-z_][\w.-]*):(?![:])/', $expression, $prefixes);
            foreach ($prefixes[1] as $i => $prefix) {
                $xpath->registerNamespace($prefix, 'urn:api-studio:validation:' . $i);
            }
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        error_clear_last();
        try {
            // @: an invalid expression is an answer (invalid_expression), not a PHP warning of the request (no
            // process-wide error handler: FrankenPHP workers keep it).
            $result = @$xpath->evaluate($expression);
            $failed = error_get_last() !== null || libxml_get_errors() !== [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($failed) {
            throw new InvalidArgumentException('invalid_expression');
        }
        if ($result instanceof DOMNodeList) {
            if ($result->length > self::MAX_NODES) {
                throw new LengthException('too_many_nodes');
            }
            $values = [];
            foreach ($result as $node) {
                if ($node instanceof DOMNode) {
                    $values[] = (string) $node->textContent;
                }
            }

            return $values;
        }
        if (is_bool($result)) {
            return [$result ? 'true' : 'false'];
        }
        if (is_float($result)) {
            return [self::number($result)];
        }
        if (is_string($result)) {
            return [$result];
        }

        // DOMXPath::evaluate() answers a node list, a float, a string or a bool (false on failure, handled above).
        throw new InvalidArgumentException('invalid_expression'); // @codeCoverageIgnore
    }

    private static function number(float $value): string
    {
        return $value == (int) $value ? (string) (int) $value : (string) $value;
    }
}
