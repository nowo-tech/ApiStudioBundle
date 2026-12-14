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
use XMLReader;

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
use const PHP_INT_MAX;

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
 * - the INPUT, measured in linear time before anything runs, answers `too_large` when it has more than
 *   `$maxDocumentNodes` nodes (elements, text, comments, processing instructions and attributes;
 *   `runner.assertion_max_xml_nodes`, default {@see self::DEFAULT_MAX_DOCUMENT_NODES}) or more than
 *   `$maxDocumentBytes` bytes of text, attribute, comment and processing-instruction values
 *   (`runner.assertion_max_xml_bytes`, default {@see self::DEFAULT_MAX_DOCUMENT_BYTES}; audit ZIH-8); {@see self::load()}
 *   already refused a body with an element that has more than {@see self::MAX_NAMESPACES_IN_SCOPE} namespace
 *   declarations in scope or a namespace URI longer than {@see self::MAX_NAMESPACE_URI_BYTES}, before the tree is built
 *   (libxml copies and de-duplicates namespace nodes in quadratic time and memory, the bundle's own prefix registration
 *   included; audits ZIH-7 / ZIH-10), and the bytes of the URIs declared count against `$maxDocumentBytes`;
 * - the EXPRESSION ({@see self::isTooComplex()}, `too_complex`): the `namespace` axis (audit ZIH-7) and the
 *   `following` / `preceding` axes anywhere; the
 *   `following-sibling` / `preceding-sibling` axes outside a predicate; predicates nested deeper than
 *   {@see self::MAX_PREDICATE_DEPTH}; inside a predicate the union `|`, the `ancestor` (and `-or-self`) axes and
 *   absolute paths; and at most one "wide" step inside the predicates of the whole expression (`..`, `parent::`,
 *   `following-sibling::`, `preceding-sibling::`, `//`, `descendant` and `descendant-or-self`), none when a
 *   predicate is nested in another.
 *
 * What is left is at worst quadratic in the node count and linear in the bytes for each node (a string value of an
 * ancestor holds at most the whole text): under a second at the default caps (measured up to 0.7 s). A caller's
 * {@see EvaluationDeadline} is checked before the expression runs and while its nodes are read. Needs ext-dom.
 * Stateless.
 */
final class XmlXPath
{
    public const MAX_LENGTH = 512;

    public const MAX_NODES = 10_000;

    /** Largest document evaluated by default (`runner.assertion_max_xml_nodes`). */
    public const DEFAULT_MAX_DOCUMENT_NODES = 5_000;

    /** Most bytes of text, attribute, comment and processing-instruction values evaluated by default (`runner.assertion_max_xml_bytes`, 256 KiB). */
    public const DEFAULT_MAX_DOCUMENT_BYTES = 262_144;

    /** Most namespace declarations in scope on one element (the document is not evaluated above it). */
    public const MAX_NAMESPACES_IN_SCOPE = 64;

    /** Longest namespace URI of a document evaluated (audit ZIH-10: `namespace-uri()` returns it for every node). */
    public const MAX_NAMESPACE_URI_BYTES = 2_048;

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
        if (preg_match('/\b(?:following|preceding|namespace)\s*::/', $code) === 1) {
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
     * @throws InvalidArgumentException when it is not well-formed XML, carries a DOCTYPE (`dtd_refused`), an element
     *                                  with more than {@see self::MAX_NAMESPACES_IN_SCOPE} namespaces in scope or a
     *                                  namespace URI longer than {@see self::MAX_NAMESPACE_URI_BYTES} (`too_large`)
     */
    public static function load(string $xml): DOMDocument
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            throw new InvalidArgumentException('dtd_refused');
        }
        // 1.28.0 (audit ZIH-7): before the tree is built, so no namespace node is ever copied (XPath and the prefix
        // registration of evaluate() included).
        if ($xml !== '' && self::namespaces($xml)['refused']) {
            throw new InvalidArgumentException('too_large');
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
     * @param int|null $maxDocumentBytes largest document evaluated (bytes of its values), null for no limit
     *
     * @throws InvalidArgumentException when the expression does not compile (`invalid_expression`), is refused for its
     *                                  cost (`too_complex`) or the document is larger than `$maxDocumentNodes` /
     *                                  `$maxDocumentBytes` (`too_large`)
     * @throws LengthException when it selects more than {@see self::MAX_NODES} nodes, or past `$deadline`
     *                         ({@see EvaluationTooComplexException})
     *
     * @return list<string>
     */
    public static function evaluate(DOMDocument $document, string $expression, bool $anyPrefix = false, ?EvaluationDeadline $deadline = null, ?int $maxDocumentNodes = self::DEFAULT_MAX_DOCUMENT_NODES, ?int $maxDocumentBytes = self::DEFAULT_MAX_DOCUMENT_BYTES): array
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
        // Audit ZIH-8: the bytes a string value can hold (any node's is part of the whole text).
        if ($maxDocumentBytes !== null) {
            $bytes = self::textBytes($document, $xpath);
            // Audit ZIH-10: the namespace URIs declared count with the text (serialising is linear here: the node cap
            // held and load() refused too many or too long declarations).
            if ($bytes > $maxDocumentBytes || $bytes + self::namespaces((string) $document->saveXML())['bytes'] > $maxDocumentBytes) {
                throw new InvalidArgumentException('too_large');
            }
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

    /**
     * The namespace declarations of `$xml`, read in one linear pass: the bytes of the URIs declared, and whether an
     * element has more than {@see self::MAX_NAMESPACES_IN_SCOPE} in scope or a URI is longer than
     * {@see self::MAX_NAMESPACE_URI_BYTES} (the pass stops there). A body that is not XML answers what was read, the
     * parser refuses it next.
     *
     * @return array{refused: bool, bytes: int}
     */
    private static function namespaces(string $xml): array
    {
        $reader = XMLReader::XML($xml, null, LIBXML_NONET);
        if (!$reader instanceof XMLReader) {
            return ['refused' => true, 'bytes' => PHP_INT_MAX]; // @codeCoverageIgnore
        }
        $scopes   = [0];
        $bytes    = 0;
        $refused  = false;
        $previous = libxml_use_internal_errors(true);
        try {
            while (!$refused && $reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                $depth    = $reader->depth;
                $declared = 0;
                if ($reader->moveToFirstAttribute()) {
                    do {
                        if ($reader->namespaceURI === 'http://www.w3.org/2000/xmlns/') {
                            ++$declared;
                            $length = strlen($reader->value);
                            $bytes += $length;
                            $refused = $refused || $length > self::MAX_NAMESPACE_URI_BYTES;
                        }
                    } while ($reader->moveToNextAttribute());
                    $reader->moveToElement();
                }
                $inScope = ($scopes[$depth] ?? 0) + $declared;
                $refused = $refused || $inScope > self::MAX_NAMESPACES_IN_SCOPE;
                if (!$reader->isEmptyElement) {
                    $scopes[$depth + 1] = $inScope;
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return ['refused' => $refused, 'bytes' => $bytes];
    }

    /**
     * Bytes of the text, attribute, comment and processing-instruction values of `$document` (linear: the node cap
     * was checked first).
     */
    private static function textBytes(DOMDocument $document, DOMXPath $xpath): int
    {
        $bytes  = strlen((string) $document->documentElement?->textContent);
        $others = $xpath->query('//@* | //comment() | //processing-instruction()');
        foreach ($others instanceof DOMNodeList ? $others : [] as $node) {
            $bytes += strlen((string) $node->nodeValue);
        }

        return $bytes;
    }

    private static function number(float $value): string
    {
        return $value == (int) $value ? (string) (int) $value : (string) $value;
    }
}
