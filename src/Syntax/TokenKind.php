<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

enum TokenKind
{
    case Identifier;
    case Keyword;
    case Number;
    case String;
    /** An operator or punctuation symbol, with synonyms already mapped to one spelling. */
    case Symbol;
    /** A proof step number: `<1>`, `<*>` or `<+>`. */
    case ProofStep;
    /** A line of four or more dashes. */
    case Separator;
    /** A line of four or more equal signs: the end of the module. */
    case End;
    case Eof;
}
