<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\ClassInfo;
use TlaPhp\Php\DocTypeParser;

final class DocTypeParserTest extends TestCase
{
    /** @return iterable<array{string, string|null}> the text of a tag, and the type read from it */
    public static function types(): iterable
    {
        yield ['int', 'int'];
        yield ['int $x how many', 'int'];
        yield ['int<0, 5>', 'int<0, 5>'];
        yield ['int<-3,max>', 'int<-3, max>'];
        yield ['positive-int', 'int<1, max>'];
        yield ['non-negative-int|null', 'int<0, max>|null'];
        yield ['1|2|1', '1|2'];
        yield ["'a'|\"b\"", "'a'|'b'"];
        yield ['?bool', 'bool|null'];
        yield ['non-empty-string', 'non-empty-string'];
        yield ['list<int>', 'list<int>'];
        yield ['non-empty-list<list<?int>>', 'non-empty-list<list<int|null>>'];
        yield ['array<string, int<0, 3>>', 'array<string, int<0, 3>>'];
        yield ['Suit', 'Suit'];
        yield ['Suit::Hearts|Suit::Spades', 'Suit::Hearts|Suit::Spades'];
        yield ['(int)', 'int'];
        // Not read, or not said precisely enough: the native type is used.
        yield ['int[]', null];
        yield ['array<int>', null];
        yield ['array{a: int}', null];
        yield ['int|string', null];
        yield ['int<5>', null];
        yield ['int<max, 0>', null];
        yield ['Suit::Clubs', null];
        yield ['Missing', null];
        yield ['array<bool, int>', null];
        yield ['callable(int): bool', null];
        yield ['', null];
    }

    #[DataProvider('types')]
    public function testReadsTypes(string $text, ?string $expected): void
    {
        $suit = new ClassInfo('Suit', 'Suit', 'Suit.php', 1, true);
        $suit->cases = ['Hearts' => null, 'Spades' => null];
        $type = DocTypeParser::parse($text, static fn (string $name) => $name === 'Suit' ? $suit : null);
        self::assertSame($expected, $type === null ? null : (string) $type);
    }

    public function testFindsTags(): void
    {
        $comment = <<<'DOC'
            /**
             * Moves things.
             *
             * @param int $from
             * @param array<string,
             *     int> $to
             * @param string $total
             * @phpstan-param 'a'|'b' $total
             * @return bool
             */
            DOC;
        self::assertSame('int $from', DocTypeParser::findTag($comment, 'param', 'from'));
        self::assertStringStartsWith('array<string,', (string) DocTypeParser::findTag($comment, 'param', 'to'));
        self::assertSame("'a'|'b' \$total", DocTypeParser::findTag($comment, 'param', 'total'));
        self::assertNull(DocTypeParser::findTag($comment, 'param', 'tot'));
        self::assertSame('bool', DocTypeParser::findTag($comment, 'return'));
        self::assertSame('int', DocTypeParser::findTag('/** @var int */', 'var'));
        self::assertNull(DocTypeParser::findTag(null, 'var'));
    }
}
