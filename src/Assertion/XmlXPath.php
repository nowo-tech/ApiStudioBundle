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
use function preg_replace;
use function strlen;

use const LIBXML_NONET;

/**
 * XPath 1.0 over an XML / SOAP response (1.27.0, spec 004 FR-TEST-002), XXE-safe:
 *
 * - a document with a DOCTYPE is refused before parsing (no DTD, no entity of any kind is ever loaded or expanded),
 *   and again after parsing whatever its encoding (UTF-16 / UTF-32 bodies hide the bytes from the first check: 1.28.0,
 *   audit ZIC-5);
 * - parsed with `LIBXML_NONET` and without `LIBXML_NOENT` / `LIBXML_DTDLOAD` / `LIBXML_PARSEHUGE` (libxml's own depth
 *   and size limits stay on);
 * - no PHP function is registered on the XPath object (no `php:function`);
 * - the namespaces declared on the root element are registered under their prefixes (`soap:Envelope`), anything else
 *   is reached with `local-name()`.
 *
 * Expressions of at most {@see self::MAX_LENGTH} characters; at most {@see self::MAX_NODES} nodes are read. XPath runs
 * in one native call that cannot be interrupted, so its cost is bounded before it starts (1.28.0, audits ZIC-1 and
 * ZIH-1):
 *
 * - the INPUT: a document of more than `$maxDocumentNodes` nodes (elements, text, comments, processing instructions
 *   and attributes, counted in linear time; `runner.assertion_max_xml_nodes`, default
 *   {@see self::DEFAULT_MAX_DOCUMENT_NODES}) is not evaluated (`too_large`);
 * - the EXPRESSION ({@see self::isTooComplex()}, `too_complex`): the `following` / `preceding` axes anywhere; the
 *   `following-sibling` / `preceding-sibling` axes outside a predicate; predicates nested deeper than
 *   {@see self::MAX_PREDICATE_DEPTH}; inside a predicate the union `|`, the `ancestor` (and `-or-self`) axes and
 *   absolute paths; and at most one "wide" step inside the predicates of the whole expression (`..`, `parent::`,
 *   `following-sibling::`, `preceding-sibling::`, `//`, `descendant` and `descendant-or-self`), none when a
 *   predicate is nested in another.
 *
 * What is left is at worst quadratic in a capped document: about half a second at the default cap. A caller's
 * {@see EvaluationDeadline} is checked before the expression runs and while its nodes are read. Needs ext-dom.
 * Stateless.
 */
final class XmlXPath
{
    public const MAX_LENGTH = 512;

    public const MAX_NODES = 10_000;

    /** Largest document evaluated by default (`runner.assertion_max_xml_nodes`). */
    public const DEFAULT_MAX_DOCUMENT_NODES = 5_000;

    /** Deepest predicate nesting (`a[b[c]]` = 2). */
    public const MAX_PREDICATE_DEPTH = 2;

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
     * Whether `$expression` is refused for its cost (see the class description): the save form says so, an
     * evaluation answers `too_complex` without running it.
     */
    public static function isTooComplex(string $expression): bool
    {
        // String literals are data, never syntax.
        $code = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $expression);
        if (preg_match('/\b(?:following|preceding)\s*::/', $code) === 1) {
            return true;
        }

        // What is inside predicates, each predicate opened by its `[` (outside text becomes a line break).
        $inside  = '';
        $outside = '';
        $depth   = 0;
        $nested  = false;
        for ($i = 0, $length = strlen($code); $i < $length; ++$i) {
            $char = $code[$i];
            if ($char === '[') {
                if (++$depth > self::MAX_PREDICATE_DEPTH) {
                    return true;
                }
                $nested = $nested || $depth > 1;
            } elseif ($char === ']') {
                $depth = $depth > 0 ? $depth - 1 : 0;
                $char  = "\n";
            }
            $inside .= $depth > 0 ? $char : "\n";
            $outside .= $depth > 0 ? "\n" : $char;
        }

        // 1.28.0 (audit ZIH-2): the sibling axes only inside a predicate, where the steps below are counted.
        if (preg_match('/\b(?:following|preceding)-sibling\s*::/', $outside) === 1) {
            return true;
        }
        if (preg_match('~\||\bancestor(?:-or-self)?\s*::|(?:[\[(,=<>+]|\s-|\s(?:and|or|div|mod))\s*/~', $inside) === 1) {
            return true;
        }

        // 1.28.0 (audit ZIH-1): each wide step multiplies the work by the size of the document.
        $wide = preg_match_all('~\.\.|//|\b(?:parent|following-sibling|preceding-sibling|descendant|descendant-or-self)\s*::~', $inside);

        return $wide > ($nested ? 0 : 1);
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
        // 1.28.0 (audit ZIC-5): a DOCTYPE the byte check could not see (UTF-16 / UTF-32 body). Nothing was loaded or
        // expanded (no LIBXML_NOENT / LIBXML_DTDLOAD), the document is refused all the same.
        if ($document->doctype !== null) {
            throw new InvalidArgumentException('dtd_refused');
        }

        return $document;
    }

    /**
     * The string values `$expression` selects (a node set: each node's text; a number, string or boolean result: that
     * value as text).
     *
     * @param int|null $maxDocumentNodes largest document evaluated (nodes and attributes), null for no limit
     *
     * @throws InvalidArgumentException when the expression does not compile (`invalid_expression`), is refused for its
     *                                  cost (`too_complex`) or the document is larger than `$maxDocumentNodes`
     *                                  (`too_large`)
     * @throws LengthException when it selects more than {@see self::MAX_NODES} nodes, or past `$deadline`
     *                         ({@see EvaluationTooComplexException})
     *
     * @return list<string>
     */
    public static function evaluate(DOMDocument $document, string $expression, bool $anyPrefix = false, ?EvaluationDeadline $deadline = null, ?int $maxDocumentNodes = self::DEFAULT_MAX_DOCUMENT_NODES): array
    {
        if ($expression === '' || strlen($expression) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('invalid_expression');
        }
        if (self::isTooComplex($expression)) {
            throw new InvalidArgumentException('too_complex');
        }
        $deadline ??= EvaluationDeadline::none();
        $deadline->check();

        $xpath = new DOMXPath($document);
        // 1.28.0 (audit ZIH-1): the size of the input, counted in linear time, bounds whatever the expression costs.
        if ($maxDocumentNodes !== null && (int) $xpath->evaluate('count(//node()) + count(//@*)') > $maxDocumentNodes) {
            throw new InvalidArgumentException('too_large');
        }
        $root = $document->documentElement;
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
                $deadline->check();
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
