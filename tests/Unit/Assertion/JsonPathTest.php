<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Assertion;

use InvalidArgumentException;
use LengthException;
use Nowo\ApiStudioBundle\Assertion\EvaluationDeadline;
use Nowo\ApiStudioBundle\Assertion\EvaluationTooComplexException;
use Nowo\ApiStudioBundle\Assertion\JsonPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_fill;
use function str_repeat;
use function usleep;

final class JsonPathTest extends TestCase
{
    private const DOCUMENT = [
        'id'    => 7,
        'items' => [['name' => 'a', 'tags' => ['x']], ['name' => 'b', 'tags' => []]],
        'meta'  => ['name' => 'm', 'a.b' => 1, "it's" => 2, '0' => 'zero'],
    ];

    /**
     * @return iterable<string, array{0: string, 1: list<mixed>}>
     */
    public static function selections(): iterable
    {
        yield 'root' => ['$', [self::DOCUMENT]];
        yield 'member' => ['$.id', [7]];
        yield 'nested' => ['$.items[0].name', ['a']];
        yield 'negative index' => ['$.items[-1].name', ['b']];
        yield 'index out of range' => ['$.items[5]', []];
        yield 'negative out of range' => ['$.items[-5]', []];
        yield 'index of an object' => ['$.meta[0]', []];
        yield 'quoted member' => ["\$['meta']['a.b']", [1]];
        yield 'double quoted' => ['$["meta"]["a.b"]', [1]];
        yield 'escaped quote' => ["\$.meta['it\\'s']", [2]];
        yield 'digit member of an object' => ['$.meta.0', ['zero']];
        yield 'member of a list' => ['$.items.name', []];
        yield 'digit member of a list' => ['$.items.1.name', ['b']];
        yield 'wildcard' => ['$.items[*].name', ['a', 'b']];
        yield 'dot wildcard' => ['$.items.*.name', ['a', 'b']];
        yield 'deep' => ['$..name', ['a', 'b', 'm']];
        yield 'deep wildcard' => ['$.items[1]..*', ['b', []]];
        yield 'missing' => ['$.nope.deeper', []];
        yield 'member of a scalar' => ['$.id.x', []];
        yield 'spaces in brackets' => ['$.items[ 0 ].name', ['a']];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('selections')]
    public function testSelect(string $expression, array $expected): void
    {
        self::assertSame($expected, JsonPath::select(self::DOCUMENT, $expression));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsupported(): iterable
    {
        yield 'empty' => [''];
        yield 'no root' => ['items'];
        yield 'filter' => ['$.items[?(@.name)]'];
        yield 'slice' => ['$.items[0:1]'];
        yield 'union' => ['$.items[0,1]'];
        yield 'trailing dot' => ['$.'];
        yield 'too long' => ['$' . str_repeat('.a', 200)];
    }

    #[DataProvider('unsupported')]
    public function testUnsupportedSyntax(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        JsonPath::parse($expression);
    }

    public function testParse(): void
    {
        self::assertSame([['member', 'a'], ['index', -1], ['all', null], ['deep', 'b'], ['deep', null], ['all', null]], JsonPath::parse('$.a[-1][*]..b..*.*'));
    }

    public function testWideSelectionsStop(): void
    {
        $wide = ['list' => array_fill(0, JsonPath::MAX_NODES + 1, 1)];
        try {
            JsonPath::select($wide, '$.list[*]');
            self::fail('a selection past the node cap stops');
        } catch (LengthException) {
        }

        $this->expectException(LengthException::class);
        JsonPath::select($wide, '$..*');
    }

    public function testTheDeadlineStopsTheSelection(): void
    {
        // Audit ZIC-1: checked per segment and per descended container.
        self::assertSame(['a', 'b', 'm'], JsonPath::select(self::DOCUMENT, '$..name', EvaluationDeadline::in(60_000)));
        self::assertSame([7], JsonPath::select(self::DOCUMENT, '$.id', EvaluationDeadline::none()));

        $deadline = EvaluationDeadline::in(1);
        usleep(3_000);
        $this->expectException(EvaluationTooComplexException::class);
        JsonPath::select(self::DOCUMENT, '$..name', $deadline);
    }
}
