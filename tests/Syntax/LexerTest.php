<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Syntax;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Syntax\Lexer;
use TlaPhp\Syntax\Token;
use TlaPhp\Syntax\TokenKind;

final class LexerTest extends TestCase
{
    /** @return list<string> */
    private static function getTexts(string $body): array
    {
        $tokens = Lexer::tokenize("---- MODULE M ----\n{$body}\n====");
        $body = array_slice($tokens, 4, -1);
        return array_map(fn (Token $token) => $token->text, $body);
    }

    public function testSkipsTextOutsideTheModule(): void
    {
        $tokens = Lexer::tokenize("junk ( \" \n---- MODULE M ----\nx\n==== more junk \"");
        $kinds = array_map(fn (Token $token) => $token->kind, $tokens);
        self::assertSame(
            [TokenKind::Separator, TokenKind::Keyword, TokenKind::Identifier, TokenKind::Separator, TokenKind::Identifier, TokenKind::End],
            $kinds,
        );
    }

    public function testMapsOperatorSynonymsToOneSpelling(): void
    {
        self::assertSame(
            ['/\\', '\/', '~', '~', '\cup', '\cap', '\X', '<=', '<=', '>=', '/=', '<=>', '(+)'],
            self::getTexts('\land \lor \lnot \neg \union \intersect \times \leq =< \geq # \equiv \oplus'),
        );
    }

    public function testDropsComments(): void
    {
        self::assertSame(['a', 'b', 'c'], self::getTexts("a \\* line comment\n(* block (* nested *) *) b (**) c"));
    }

    public function testReadsNumbersInEveryBase(): void
    {
        $tokens = Lexer::tokenize("---- MODULE M ----\n007 \\b101 \\o17 \\h1F \\HfF 1.5\n====");
        $values = array_map(fn (Token $token) => $token->value, array_slice($tokens, 4, -1));
        self::assertSame(['7', '5', '15', '31', '255', '1.5'], $values);
    }

    public function testKeepsRangeAfterNumber(): void
    {
        self::assertSame(['1', '..', 'N'], self::getTexts('1..N'));
    }

    public function testUnescapesStrings(): void
    {
        $tokens = Lexer::tokenize("---- MODULE M ----\n\"a\\\"b\\\\c\\n\"\n====");
        self::assertSame("a\"b\\c\n", $tokens[4]->value);
    }

    public function testSplitsFairnessFromItsSubscript(): void
    {
        self::assertSame(['WF_', 'vars', '(', 'Next', ')', 'SF_', '<<', 'x', '>>', '(', 'A', ')'], self::getTexts('WF_vars(Next) SF_<<x>>(A)'));
    }

    public function testReadsActionSubscripts(): void
    {
        self::assertSame(['[]', '[', 'Next', ']_', 'vars', '<<', 'A', '>>_', 'v'], self::getTexts('[][Next]_vars <<A>>_v'));
    }

    public function testReadsProofSteps(): void
    {
        $tokens = Lexer::tokenize("---- MODULE M ----\n<1>2. x <*> <1>QED <<1>>\n====");
        self::assertTrue($tokens[4]->is(TokenKind::ProofStep, '<1>2.'));
        self::assertTrue($tokens[6]->is(TokenKind::ProofStep, '<*>'));
        self::assertTrue($tokens[7]->is(TokenKind::ProofStep, '<1>'));
        self::assertTrue($tokens[8]->isKeyword('QED'));
        self::assertTrue($tokens[9]->isSymbol('<<'));
    }

    public function testTracksLinesAndColumns(): void
    {
        $tokens = Lexer::tokenize("---- MODULE M ----\n  x ==\n    y\n====", 'M.tla');
        self::assertSame('M.tla:2:3', (string) $tokens[4]->span);
        self::assertSame('M.tla:3:5', (string) $tokens[6]->span);
    }

    /** @return iterable<string, array{string}> */
    public static function provideBadInput(): iterable
    {
        yield 'unknown backslash operator' => ['\foo'];
        yield 'unterminated string' => ['"abc'];
        yield 'unterminated comment' => ['(* abc'];
        yield 'bad escape' => ['"\q"'];
    }

    #[DataProvider('provideBadInput')]
    public function testRejectsBadInput(string $body): void
    {
        $this->expectException(TlaSyntaxError::class);
        Lexer::tokenize("---- MODULE M ----\n{$body}\n====");
    }

    public function testRequiresAModuleHeader(): void
    {
        $this->expectException(TlaSyntaxError::class);
        $this->expectExceptionMessage('No `---- MODULE` header found');
        Lexer::tokenize('x == 1');
    }
}
