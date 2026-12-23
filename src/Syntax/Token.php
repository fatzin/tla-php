<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        /** The token's text. Operator synonyms such as `\land` are stored as `/\`. */
        public string $text,
        public Span $span,
        /** A number's decimal digits, or a string's unescaped value. */
        public ?string $value = null,
    ) {
    }

    public function is(TokenKind $kind, ?string $text = null): bool
    {
        return $this->kind === $kind && ($text === null || $this->text === $text);
    }

    public function isSymbol(string $text): bool
    {
        return $this->kind === TokenKind::Symbol && $this->text === $text;
    }

    public function isKeyword(string $text): bool
    {
        return $this->kind === TokenKind::Keyword && $this->text === $text;
    }

    public function describe(): string
    {
        return match ($this->kind) {
            TokenKind::Eof => 'end of file',
            TokenKind::End => 'end of module',
            TokenKind::Separator => 'separator line',
            default => "`{$this->text}`",
        };
    }
}
