<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Security;

use Nowo\ApiStudioBundle\Controller\ApiExecuteController;
use Nowo\ApiStudioBundle\Controller\ScriptSendRequestController;
use Nowo\ApiStudioBundle\Runner\CollectionRunner;
use Nowo\ApiStudioBundle\Script\Runner\ProcessScriptRunner;
use Nowo\ApiStudioBundle\Script\ScriptRequestSender;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use Nowo\ApiStudioBundle\Service\RequestExecutor;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use SplFileInfo;

use function array_keys;
use function array_slice;
use function file;
use function file_get_contents;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function preg_match;
use function preg_match_all;
use function realpath;
use function sprintf;
use function strlen;
use function strpos;
use function substr;
use function token_get_all;
use function trim;

use const PREG_OFFSET_CAPTURE;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_INLINE_HTML;
use const T_VARIABLE;
use const T_WHITESPACE;

/**
 * 1.27.0 (Beacon Q1): every code path that sends a request — a caller of {@see RequestExecutor::execute()} or of
 * {@see ScriptRequestSender::send()} — asks the host's run check ({@see ApiStudioLimitGuard})
 * earlier in the same method. A new sender fails here until it is listed below and asks the check before it sends.
 *
 * 1.27.1 (audit ZIC-2): scanned from the PHP tokens of every file of `src/` (classes, traits, interfaces, enums,
 * comments left out): any reference to either class — an import (aliased or not), `::class`, `new`, a parameter or
 * property type (constructor, controller action, any method), a service-locator `get()` by class name or string, a
 * service reference in the bundle's YAML config — outside the allow-lists fails. In each known sender, the property is
 * read only in the checked method, only the constructor receives the class, and the file holds exactly one `execute()`
 * / `send()` call; no other file reads a property of that name.
 */
final class RunCheckSendersTest extends TestCase
{
    /**
     * The known senders: class => [property holding the executor / sender, method that sends].
     *
     * @var array<class-string, array{0: string, 1: string}>
     */
    private const SENDERS = [
        ApiExecuteController::class        => ['requestExecutor', 'execute'],
        CollectionRunner::class            => ['executor', 'runOne'],
        ProcessScriptRunner::class         => ['sender', 'sendResult'],
        ScriptSendRequestController::class => ['sender', 'send'],
    ];

    /** Files that only import a class for a docblock `{@see}` (exactly one code reference: the `use` line). */
    private const DOC_ONLY = [
        'Security/ExecutionUrlValidator.php',
    ];

    /** The classes themselves. */
    private const DEFINITIONS = [
        'Service/RequestExecutor.php',
        'Script/ScriptRequestSender.php',
    ];

    /** Service references allowed in `src/Resources/config` (the server runner's sender argument). */
    private const CONFIG_REFERENCES = [
        "\$sender: '@Nowo\\ApiStudioBundle\\Script\\ScriptRequestSender'",
    ];

    public function testEveryReferenceToASenderClassIsKnown(): void
    {
        $known = [];
        foreach (array_keys(self::SENDERS) as $class) {
            $known[$this->relativeFile($class)] = true;
        }

        $found = [];
        foreach ($this->sourceFiles() as $relative => $source) {
            if (in_array($relative, self::DEFINITIONS, true)) {
                continue;
            }
            $references = $this->references($source);
            if ($references === 0) {
                continue;
            }
            if (in_array($relative, self::DOC_ONLY, true)) {
                self::assertSame(1, $references, sprintf('%s now uses RequestExecutor / ScriptRequestSender in code: list it in SENDERS and ask ApiStudioLimitGuard before it sends.', $relative));
                self::assertSame(1, preg_match('/^use Nowo\\\\ApiStudioBundle\\\\(?:Service\\\\RequestExecutor|Script\\\\ScriptRequestSender);$/m', $source), $relative . ' imports the class for a docblock only.');

                continue;
            }
            $found[$relative] = true;
        }
        ksort($found);
        ksort($known);

        self::assertSame(array_keys($known), array_keys($found), 'A file of src/ references RequestExecutor / ScriptRequestSender: list it in SENDERS and ask ApiStudioLimitGuard before it sends.');
    }

    public function testTheBundleConfigReferencesASenderOnlyWhereKnown(): void
    {
        $found = [];
        foreach (glob(__DIR__ . '/../../../src/Resources/config/*') ?: [] as $file) {
            foreach (file($file) ?: [] as $line) {
                if (preg_match('/@\??Nowo\\\\?ApiStudioBundle\\\\?(?:Service\\\\?RequestExecutor|Script\\\\?ScriptRequestSender)\b|service\([^)]*(?:RequestExecutor|ScriptRequestSender)/i', $line) === 1) {
                    $found[] = trim($line);
                }
            }
        }

        self::assertSame(self::CONFIG_REFERENCES, $found, 'A service of the bundle config is wired with a RequestExecutor / ScriptRequestSender: it must ask the run check before it sends.');
    }

    public function testTheScanSeesEveryFormOfReference(): void
    {
        // The detector itself: each form counts, comments and look-alike names do not.
        $forms = [
            '<?php use Nowo\ApiStudioBundle\Service\RequestExecutor as Sender;',
            '<?php function a(\Nowo\ApiStudioBundle\Service\RequestExecutor $e) {}',
            '<?php $x = new RequestExecutor();',
            '<?php $this->container->get(RequestExecutor::class);',
            "<?php \$this->container->get('Nowo\\ApiStudioBundle\\Script\\ScriptRequestSender');",
            '<?php $class = "Nowo\\ApiStudioBundle\\Service\\requestexecutor";',
            '<?php trait T { public function run(ScriptRequestSender|null $s): void {} }',
        ];
        foreach ($forms as $form) {
            self::assertSame(1, $this->references($form), $form);
        }
        self::assertSame(0, $this->references("<?php\n// RequestExecutor\n/** {@see ScriptRequestSender} */\n\$requestExecutorCount = 1;"));
    }

    public function testEveryKnownSenderAsksTheRunCheckBeforeItSends(): void
    {
        foreach (self::SENDERS as $class => [$property, $method]) {
            $body = $this->methodSource($class, $method);
            $call = $class === ProcessScriptRunner::class || $class === ScriptSendRequestController::class ? 'send' : 'execute';
            self::assertSame(1, preg_match(sprintf('/\$this->%s->%s\(/', $property, $call), $body, $send, PREG_OFFSET_CAPTURE), sprintf('%s::%s() no longer sends through $this->%s->%s(): update SENDERS.', $class, $method, $property, $call));
            self::assertSame(1, preg_match('/\$this->limits\??->checkRequestRun(?:For)?\(/', $body, $check, PREG_OFFSET_CAPTURE), sprintf('%s::%s() sends without asking ApiStudioLimitGuard.', $class, $method));
            self::assertLessThan($send[0][1], $check[0][1], sprintf('%s::%s() asks the run check after it sends.', $class, $method));
        }
    }

    public function testEachSenderCallsItsSenderOnlyFromTheCheckedMethod(): void
    {
        foreach (self::SENDERS as $class => [$property, $method]) {
            $source = $this->classSource($class);
            $body   = $this->methodSource($class, $method);
            $calls  = preg_match_all('/->\s*(?:execute|send)\s*\(/i', $source);
            self::assertSame(1, $calls, sprintf('%s calls execute() / send() more than once: each call must ask the run check (list it).', $class));
            self::assertSame(1, preg_match_all('/->\s*(?:execute|send)\s*\(/i', $body), sprintf('%s sends outside %s().', $class, $method));
            // Every read of the property is in the checked method (no copy into a variable elsewhere).
            self::assertSame(preg_match_all(sprintf('/->\s*%s\b/', $property), $source), preg_match_all(sprintf('/->\s*%s\b/', $property), $body), sprintf('%s reads $this->%s outside %s().', $class, $property, $method));
            self::assertStringContainsString(sprintf('$this->%s->', $property), $body);

            // Only the constructor receives the executor / sender (no controller action or method argument).
            foreach ((new ReflectionClass($class))->getMethods() as $candidate) {
                if ($candidate->getName() === '__construct') {
                    continue;
                }
                foreach ($candidate->getParameters() as $parameter) {
                    self::assertFalse($this->isSenderType($parameter->getType()), sprintf('%s::%s() receives a sender as $%s.', $class, $candidate->getName(), $parameter->getName()));
                }
            }
        }
    }

    public function testNoOtherFileReadsASenderProperty(): void
    {
        $known = [];
        foreach (array_keys(self::SENDERS) as $class) {
            $known[] = $this->relativeFile($class);
        }
        foreach ($this->sourceFiles() as $relative => $source) {
            if (in_array($relative, $known, true)) {
                continue;
            }
            // A trait used by a sender would reach the property by name without naming the class.
            self::assertSame(0, preg_match('/->\s*(?:requestExecutor|executor|sender)\b/', $source), $relative . ' reads a property named like a sender: if it sends, list it in SENDERS.');
        }
    }

    public function testProcessScriptRunnerRefusesARunWithoutTargetWhenAListenerIsWired(): void
    {
        // Beacon Q-AS-1: the other way a server script could send unchecked is closed in converse().
        $body = $this->methodSource(ProcessScriptRunner::class, 'converse');

        self::assertStringContainsString('hasRunCheckListeners()', $body);
        self::assertStringContainsString('refusedResult(', $body);
    }

    /**
     * The references to RequestExecutor / ScriptRequestSender in PHP code (names, strings; comments left out).
     */
    private function references(string $source): int
    {
        $count = 0;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_VARIABLE, T_WHITESPACE, T_INLINE_HTML], true)) {
                continue;
            }
            if (preg_match('/(?<![A-Za-z0-9_])(?:RequestExecutor|ScriptRequestSender)(?![A-Za-z0-9_])/i', $token[1]) === 1) {
                ++$count;
            }
        }

        return $count;
    }

    private function isSenderType(?ReflectionType $type): bool
    {
        $types = $type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType ? $type->getTypes() : [$type];
        foreach ($types as $single) {
            if ($single instanceof ReflectionNamedType && in_array($single->getName(), [RequestExecutor::class, ScriptRequestSender::class], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every PHP file of `src/`, by path relative to `src/`.
     *
     * @return iterable<string, string>
     */
    private function sourceFiles(): iterable
    {
        $root  = (string) realpath(__DIR__ . '/../../../src') . '/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                yield substr($file->getPathname(), strlen($root)) => (string) file_get_contents($file->getPathname());
            }
        }
    }

    /**
     * @param class-string $class
     */
    private function relativeFile(string $class): string
    {
        $file = (string) (new ReflectionClass($class))->getFileName();

        return substr($file, strlen((string) realpath(__DIR__ . '/../../../src') . '/'));
    }

    /**
     * @param class-string $class
     */
    private function classSource(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();
        self::assertIsString($file);

        return (string) file_get_contents($file);
    }

    /**
     * @param class-string $class
     */
    private function methodSource(string $class, string $method): string
    {
        $reflection = (new ReflectionClass($class))->getMethod($method);
        $file       = $reflection->getFileName();
        $lines      = is_string($file) ? file($file) : false;
        self::assertIsArray($lines);
        $start = (int) $reflection->getStartLine();
        $body  = implode('', array_slice($lines, $start - 1, (int) $reflection->getEndLine() - $start + 1));
        self::assertNotFalse(strpos($body, 'function ' . $method));

        return $body;
    }
}
