<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

use TlaPhp\Error\TlaSyntaxError;

/**
 * Splits a TLA+ module into tokens.
 *
 * Text before the first `---- MODULE` line and after the closing `====` line is
 * ignored, as SANY does. Comments are dropped.
 */
final class Lexer
{
    public const array KEYWORDS = [
        'ASSUME', 'ASSUMPTION', 'AXIOM', 'BOOLEAN', 'CASE', 'CHOOSE', 'CONSTANT', 'CONSTANTS',
        'COROLLARY', 'DOMAIN', 'ELSE', 'ENABLED', 'EXCEPT', 'EXTENDS', 'FALSE', 'IF', 'IN',
        'INSTANCE', 'LAMBDA', 'LEMMA', 'LET', 'LOCAL', 'MODULE', 'OTHER', 'PROPOSITION',
        'RECURSIVE', 'STRING', 'SUBSET', 'THEN', 'THEOREM', 'TRUE', 'UNCHANGED', 'UNION',
        'VARIABLE', 'VARIABLES', 'WITH',
        // The proof language.
        'ACTION', 'BY', 'DEF', 'DEFINE', 'DEFS', 'HAVE', 'HIDE', 'NEW', 'OBVIOUS', 'OMITTED',
        'ONLY', 'PICK', 'PROOF', 'PROVE', 'QED', 'STATE', 'SUFFICES', 'TAKE', 'TEMPORAL',
        'USE', 'WITNESS',
    ];

    /** What may come right after a step's level, as in `<1>QED`, where a name could also be. */
    private const string STEP_KEYWORDS = 'ASSUME|CASE|DEFINE|HAVE|HIDE|INSTANCE|PICK|QED|SUFFICES|TAKE|USE|WITNESS';

    /** Operators spelled with a backslash, mapped to their canonical spelling. */
    private const array BACKSLASH_WORDS = [
        'A' => '\A', 'E' => '\E', 'AA' => '\AA', 'EE' => '\EE',
        'in' => '\in', 'notin' => '\notin',
        'cup' => '\cup', 'union' => '\cup', 'cap' => '\cap', 'intersect' => '\cap',
        'subseteq' => '\subseteq', 'subset' => '\subset', 'supseteq' => '\supseteq', 'supset' => '\supset',
        'X' => '\X', 'times' => '\X',
        'o' => '\o', 'circ' => '\o', 'cdot' => '\cdot', 'div' => '\div',
        'lnot' => '~', 'neg' => '~', 'land' => '/\\', 'lor' => '\/', 'equiv' => '<=>',
        'leq' => '<=', 'geq' => '>=',
        'prec' => '\prec', 'preceq' => '\preceq', 'succ' => '\succ', 'succeq' => '\succeq',
        'sim' => '\sim', 'simeq' => '\simeq', 'approx' => '\approx', 'asymp' => '\asymp',
        'cong' => '\cong', 'doteq' => '\doteq', 'propto' => '\propto',
        'sqsubset' => '\sqsubset', 'sqsubseteq' => '\sqsubseteq',
        'sqsupset' => '\sqsupset', 'sqsupseteq' => '\sqsupseteq',
        'sqcap' => '\sqcap', 'sqcup' => '\sqcup', 'uplus' => '\uplus',
        'oplus' => '(+)', 'ominus' => '(-)', 'odot' => '(.)', 'oslash' => '(/)', 'otimes' => '(\X)',
        'bigcirc' => '\bigcirc', 'bullet' => '\bullet', 'star' => '\star', 'wr' => '\wr',
        'll' => '\ll', 'gg' => '\gg',
    ];

    /** Symbols, longest first. */
    private const array SYMBOLS = [
        '-+->', '(\X)',
        '<=>', '|->', '::=', '...', '(+)', '(-)', '(.)', '(/)', '>>_',
        '=>', '==', '=<', '=|', '<=', '<<', '<>', '<-', '<:', '>>', '>=', '||', '|-', '|=', '->',
        '--', '-|', '-.', '++', '**', '/\\', '/=', '//', '\/', '##', '$$', '%%', '&&', '^^', '^+',
        '^*', '^#', '!!', '??', '@@', ':=', '::', ':>', '..', '[]', ']_', '~>',
        '=', '<', '>', '|', '-', '+', '*', '/', '#', '$', '%', '&', '^', '!', '?', '@', ':', '.',
        ',', '(', ')', '[', ']', '{', '}', "'", '~', '_',
    ];

    private const array SYMBOL_SYNONYMS = ['=<' => '<=', '#' => '/='];

    private string $source;
    private int $offset = 0;
    private int $line = 1;
    private int $column = 1;
    private int $length;
    /** @var list<array{int, int}> see getEnds */
    private array $ends = [];

    public function __construct(
        string $source,
        private readonly string $file = '<input>',
        /** Lex a TLC model configuration: no module header, no `====` end. */
        private readonly bool $isConfig = false,
    ) {
        $this->source = $source;
        $this->length = strlen($source);
    }

    /** @return list<Token> */
    public static function tokenize(string $source, string $file = '<input>'): array
    {
        return (new self($source, $file))->getTokens();
    }

    /** @return list<Token> */
    public static function tokenizeConfig(string $source, string $file = '<input>'): array
    {
        return (new self($source, $file, isConfig: true))->getTokens();
    }

    /** @return list<Token> */
    public function getTokens(): array
    {
        if (!$this->isConfig) {
            $this->skipToModuleHeader();
        }
        $tokens = [];
        $depth = 0;
        while (true) {
            $this->skipWhitespaceAndComments();
            if ($this->offset >= $this->length) {
                $tokens[] = new Token(TokenKind::Eof, '', $this->getSpan());
                return $tokens;
            }
            $token = $this->readToken();
            $tokens[] = $token;
            $this->ends[] = [$this->line, $this->column - 1];
            if ($token->isKeyword('MODULE')) {
                $depth++;
            } elseif ($token->kind === TokenKind::End && --$depth <= 0) {
                return $tokens;
            }
        }
    }

    /** @return list<array{int, int}> where each token returned by getTokens ends: line and column of its last character */
    public function getEnds(): array
    {
        return $this->ends;
    }

    private function skipToModuleHeader(): void
    {
        if (preg_match('/-{4,}\s*MODULE\b/', $this->source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new TlaSyntaxError('No `---- MODULE` header found', new Span($this->file, 1, 1));
        }
        $this->advance($match[0][1]);
    }

    private function readToken(): Token
    {
        $span = $this->getSpan();
        $char = $this->source[$this->offset];

        if ($char === '-' && $this->countRun('-') >= 4) {
            $this->advance($this->countRun('-'));
            return new Token(TokenKind::Separator, '----', $span);
        }
        if ($char === '=' && $this->countRun('=') >= 4) {
            $this->advance($this->countRun('='));
            return new Token(TokenKind::End, '====', $span);
        }
        if (ctype_alnum($char) || $char === '_') {
            $word = $this->peekWord();
            if ($word !== '_') {
                return $this->readWord($span);
            }
        }
        if ($char === '"') {
            return $this->readString($span);
        }
        if ($char === '\\') {
            $backslashToken = $this->readBackslash($span);
            if ($backslashToken !== null) {
                return $backslashToken;
            }
        }
        if ($char === '<' && preg_match('/<(\d+|\*|\+)>((?!(?:' . self::STEP_KEYWORDS . ')\b)[A-Za-z0-9_]+(?!\w))?\.*/A', $this->source, $match, 0, $this->offset) === 1) {
            $this->advance(strlen($match[0]));
            return new Token(TokenKind::ProofStep, $match[0], $span);
        }
        foreach (self::SYMBOLS as $symbol) {
            if (substr_compare($this->source, $symbol, $this->offset, strlen($symbol)) === 0) {
                $this->advance(strlen($symbol));
                return new Token(TokenKind::Symbol, self::SYMBOL_SYNONYMS[$symbol] ?? $symbol, $span);
            }
        }
        if ($char === '\\') {
            $this->advance(1);
            return new Token(TokenKind::Symbol, '\\', $span);
        }
        throw new TlaSyntaxError("Unexpected character `{$char}`", $span);
    }

    private function readWord(Span $span): Token
    {
        $word = $this->peekWord();
        if (str_starts_with($word, 'WF_') || str_starts_with($word, 'SF_')) {
            $this->advance(3);
            return new Token(TokenKind::Keyword, substr($word, 0, 3), $span);
        }
        if (ctype_digit($word)) {
            $this->advance(strlen($word));
            if ($this->peekChar() === '.' && ctype_digit($this->peekChar(1))) {
                $this->advance(1);
                $fraction = $this->peekWord();
                if (!ctype_digit($fraction)) {
                    throw new TlaSyntaxError("Malformed number `{$word}.{$fraction}`", $span);
                }
                $this->advance(strlen($fraction));
                return new Token(TokenKind::Number, "{$word}.{$fraction}", $span, "{$word}.{$fraction}");
            }
            return new Token(TokenKind::Number, $word, $span, self::normalizeDecimal($word));
        }
        if (preg_match('/[A-Za-z]/', $word) !== 1) {
            throw new TlaSyntaxError("`{$word}` is not a valid identifier", $span);
        }
        $this->advance(strlen($word));
        $kind = in_array($word, self::KEYWORDS, true) ? TokenKind::Keyword : TokenKind::Identifier;
        return new Token($kind, $word, $span);
    }

    private function readBackslash(Span $span): ?Token
    {
        $next = $this->peekChar(1);
        if ($next === '/' ) {
            return null;
        }
        $this->offset++;
        $word = $this->peekWord();
        $this->offset--;
        if ($word === '') {
            return null;
        }
        $number = $this->getBasedNumber($word);
        if ($number !== null) {
            $this->advance(1 + strlen($word));
            return new Token(TokenKind::Number, '\\' . $word, $span, $number);
        }
        preg_match('/^[A-Za-z]+/', $word, $match);
        $letters = $match[0] ?? '';
        if (!isset(self::BACKSLASH_WORDS[$letters])) {
            throw new TlaSyntaxError("Unknown operator `\\{$letters}`", $span);
        }
        $this->advance(1 + strlen($letters));
        return new Token(TokenKind::Symbol, self::BACKSLASH_WORDS[$letters], $span);
    }

    private function getBasedNumber(string $word): ?string
    {
        $base = match ($word[0]) {
            'b', 'B' => 2,
            'o', 'O' => 8,
            'h', 'H' => 16,
            default => null,
        };
        $digits = substr($word, 1);
        if ($base === null || $digits === '') {
            return null;
        }
        $pattern = match ($base) {
            2 => '/^[01]+$/',
            8 => '/^[0-7]+$/',
            16 => '/^[0-9a-fA-F]+$/',
        };
        if (preg_match($pattern, $digits) !== 1) {
            return null;
        }
        $value = '0';
        foreach (str_split(strtolower($digits)) as $digit) {
            $value = bcadd(bcmul($value, (string) $base), (string) hexdec($digit));
        }
        return $value;
    }

    private function readString(Span $span): Token
    {
        $this->advance(1);
        $value = '';
        while (true) {
            $char = $this->peekChar();
            if ($char === '' || $char === "\n") {
                throw new TlaSyntaxError('Unterminated string', $span);
            }
            if ($char === '"') {
                $this->advance(1);
                break;
            }
            if ($char === '\\') {
                $escaped = $this->peekChar(1);
                $value .= match ($escaped) {
                    '"' => '"',
                    '\\' => '\\',
                    't' => "\t",
                    'n' => "\n",
                    'f' => "\f",
                    'r' => "\r",
                    default => throw new TlaSyntaxError("Unknown escape `\\{$escaped}` in string", $this->getSpan()),
                };
                $this->advance(2);
                continue;
            }
            $value .= $char;
            $this->advance(1);
        }
        return new Token(TokenKind::String, '"' . $value . '"', $span, $value);
    }

    private function skipWhitespaceAndComments(): void
    {
        while ($this->offset < $this->length) {
            $char = $this->source[$this->offset];
            if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\f") {
                $this->advance(1);
                continue;
            }
            if ($char === '\\' && $this->peekChar(1) === '*') {
                $end = strpos($this->source, "\n", $this->offset);
                $this->advance(($end === false ? $this->length : $end) - $this->offset);
                continue;
            }
            if ($char === '(' && $this->peekChar(1) === '*') {
                $this->skipBlockComment();
                continue;
            }
            return;
        }
    }

    private function skipBlockComment(): void
    {
        $span = $this->getSpan();
        $depth = 0;
        while ($this->offset < $this->length) {
            if ($this->peekChar() === '(' && $this->peekChar(1) === '*') {
                $depth++;
                $this->advance(2);
                continue;
            }
            if ($this->peekChar() === '*' && $this->peekChar(1) === ')') {
                $depth--;
                $this->advance(2);
                if ($depth === 0) {
                    return;
                }
                continue;
            }
            $this->advance(1);
        }
        throw new TlaSyntaxError('Unterminated comment', $span);
    }

    private function peekWord(): string
    {
        preg_match('/[A-Za-z0-9_]*/A', $this->source, $match, 0, $this->offset);
        return $match[0];
    }

    private function countRun(string $char): int
    {
        return strspn($this->source, $char, $this->offset);
    }

    private function peekChar(int $ahead = 0): string
    {
        return $this->source[$this->offset + $ahead] ?? '';
    }

    private function advance(int $count): void
    {
        $text = substr($this->source, $this->offset, $count);
        $newlines = substr_count($text, "\n");
        if ($newlines > 0) {
            $this->line += $newlines;
            $this->column = $count - strrpos($text, "\n");
        } else {
            $this->column += $count;
        }
        $this->offset += $count;
    }

    private function getSpan(): Span
    {
        return new Span($this->file, $this->line, $this->column);
    }

    private static function normalizeDecimal(string $digits): string
    {
        $trimmed = ltrim($digits, '0');
        return $trimmed === '' ? '0' : $trimmed;
    }
}
