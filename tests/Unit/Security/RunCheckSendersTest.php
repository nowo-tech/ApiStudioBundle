<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Security;

use Error;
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
use ReflectionNamedType;
use SplFileInfo;

use function array_keys;
use function array_slice;
use function class_exists;
use function file;
use function file_get_contents;
use function implode;
use function is_string;
use function ksort;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_replace;
use function strlen;
use function strpos;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * 1.27.0 (Beacon Q1): every code path that sends a request — a caller of {@see RequestExecutor::execute()} or of
 * {@see ScriptRequestSender::send()} — asks the host's run check ({@see ApiStudioLimitGuard})
 * earlier in the same method. A new sender fails here until it is listed below and asks the check before it sends.
 * Scanned from `src/` (source text, not a running kernel): a class that receives or builds an executor or a sender.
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

    public function testEverySenderOfSrcIsKnown(): void
    {
        $found = [];
        foreach ($this->sourceClasses() as $class => $source) {
            if ($class === RequestExecutor::class || $class === ScriptRequestSender::class) {
                continue;
            }
            if ($this->receivesSender($class) || preg_match('/new\s+\\\\?(?:[\w\\\\]*\\\\)?(?:RequestExecutor|ScriptRequestSender)\s*\(/', $source) === 1) {
                $found[$class] = true;
            }
        }
        ksort($found);
        $known = self::SENDERS;
        ksort($known);

        self::assertSame(array_keys($known), array_keys($found), 'A class of src/ receives or builds a RequestExecutor / ScriptRequestSender: list it in SENDERS and ask ApiStudioLimitGuard before it sends.');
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
            $calls  = preg_match_all(sprintf('/\$this->%s->(?:execute|send)\(/', $property), $source);
            self::assertSame(1, $calls, sprintf('%s sends from more than one place: each one must ask the run check (list it).', $class));
            self::assertStringContainsString(sprintf('$this->%s->', $property), $this->methodSource($class, $method));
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
     * @param class-string $class
     */
    private function receivesSender(string $class): bool
    {
        $constructor = (new ReflectionClass($class))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ($type->getName() === RequestExecutor::class || $type->getName() === ScriptRequestSender::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return iterable<class-string, string>
     */
    private function sourceClasses(): iterable
    {
        $root  = __DIR__ . '/../../../src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+\w+/m', $source) !== 1) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root), -4);
            $class    = 'Nowo\\ApiStudioBundle\\' . str_replace('/', '\\', $relative);
            try {
                $exists = class_exists($class);
            } catch (Error) {
                // A bridge of an optional package (SearchKit, UserKit...) that is not installed: it loads no sender.
                continue;
            }
            if ($exists) {
                yield $class => $source;
            }
        }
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
