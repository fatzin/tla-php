<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** Builds TLA+ text. */
final class Tla
{
    /** Operators that generated modules define when they use them; each value lists what it needs first. */
    public const array HELPERS = [
        'PhpHas' => [[], <<<'TLA'
            \* The domain of an empty function is 1..0, where TLC cannot look for a string.
            PhpHas(f_, key_) == IF f_ = <<>> THEN FALSE ELSE key_ \in DOMAIN f_
            TLA],
        'PhpMin' => [[], 'PhpMin(a_, b_) == IF a_ < b_ THEN a_ ELSE b_'],
        'PhpMax' => [[], 'PhpMax(a_, b_) == IF a_ > b_ THEN a_ ELSE b_'],
        'PhpAbs' => [[], 'PhpAbs(a_) == IF a_ < 0 THEN -a_ ELSE a_'],
        'PhpDiv' => [['PhpAbs'], <<<'TLA'
            \* PHP rounds a quotient towards zero; \div rounds it down.
            PhpDiv(a_, b_) ==
                LET q_ == PhpAbs(a_) \div PhpAbs(b_)
                IN  IF (a_ < 0) = (b_ < 0) THEN q_ ELSE -q_
            TLA],
        'PhpMod' => [['PhpDiv'], <<<'TLA'
            \* PHP's remainder has the sign of the dividend; TLA+'s is never negative.
            PhpMod(a_, b_) == a_ - (b_ * PhpDiv(a_, b_))
            TLA],
        'PhpSum' => [[], <<<'TLA'
            RECURSIVE PhpSum(_)
            PhpSum(s_) == IF s_ = <<>> THEN 0 ELSE Head(s_) + PhpSum(Tail(s_))
            TLA],
        'PhpSumOver' => [[], <<<'TLA'
            RECURSIVE PhpSumOver(_, _)
            PhpSumOver(f_, keys_) ==
                IF keys_ = {} THEN 0
                ELSE LET k_ == CHOOSE k_ \in keys_ : TRUE
                     IN  f_[k_] + PhpSumOver(f_, keys_ \ {k_})
            TLA],
        'PhpSlice' => [['PhpMin', 'PhpMax'], <<<'TLA'
            \* array_slice(s, offset, length); without a length, pass Len(s).
            PhpSlice(s_, offset_, length_) ==
                LET first_ == IF offset_ < 0 THEN PhpMax(0, Len(s_) + offset_) ELSE PhpMin(offset_, Len(s_))
                    last_ == IF length_ < 0 THEN Len(s_) + length_ ELSE PhpMin(first_ + length_, Len(s_))
                IN  IF last_ <= first_ THEN <<>> ELSE SubSeq(s_, first_ + 1, last_)
            TLA],
        'PhpReverse' => [[], 'PhpReverse(s_) == [i_ \in DOMAIN s_ |-> s_[(Len(s_) + 1) - i_]]'],
        'PhpRange' => [['PhpAbs'], 'PhpRange(a_, b_) == [i_ \in 1..(PhpAbs(b_ - a_) + 1) |-> IF a_ <= b_ THEN a_ + (i_ - 1) ELSE a_ - (i_ - 1)]'],
    ];

    /** An expression that can stand next to any operator: itself, or between parentheses. */
    public static function wrap(string $text): string
    {
        return self::isClosed($text) ? $text : "({$text})";
    }

    /** One side of a comparison: arithmetic binds tighter than it. */
    public static function operand(string $text): string
    {
        return preg_match('/^[\w()]+( [+*-] [\w()]+)+$/', $text) === 1 ? $text : self::wrap($text);
    }

    /** What stands after `x =` to the end of a line. */
    public static function rightSide(string $text): string
    {
        return preg_match('/^(IF|LET|CHOOSE) /', $text) === 1 ? $text : self::operand($text);
    }

    /** Whether the text needs no parentheses: every operator this translator writes has spaces around it. */
    private static function isClosed(string $text): bool
    {
        if ($text[0] === '-' || $text[0] === '~') {
            return false;
        }
        $depth = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '"') {
                for ($i++; $text[$i] !== '"'; $i++) {
                    if ($text[$i] === '\\') {
                        $i++;
                    }
                }
            } elseif ($depth === 0 && ($char === ' ' || ($char === '.' && ($text[$i + 1] ?? '') === '.'))) {
                return false;
            } elseif (str_contains('([{', $char) || ($char === '<' && ($text[$i + 1] ?? '') === '<')) {
                $depth++;
                $i += $char === '<' ? 1 : 0;
            } elseif (str_contains(')]}', $char) || ($char === '>' && ($text[$i + 1] ?? '') === '>')) {
                $depth--;
                $i += $char === '>' ? 1 : 0;
            }
        }
        return true;
    }

    /** Whether repeating the text costs nothing: a name, a number, a string, an empty array. */
    public static function isAtom(string $text): bool
    {
        return preg_match('/^(\w+|-\d+|"(?:[^"\\\\]|\\\\.)*"|<<>>)$/', $text) === 1;
    }

    public static function string(string $value): string
    {
        return '"' . strtr($value, ['"' => '\"', '\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\f" => '\f', "\r" => '\r']) . '"';
    }

    /** @param list<string> $items */
    public static function tuple(array $items): string
    {
        return '<<' . implode(', ', $items) . '>>';
    }

    public static function not(string $text): string
    {
        return match ($text) {
            'TRUE' => 'FALSE',
            'FALSE' => 'TRUE',
            default => '~' . self::wrap($text),
        };
    }

    public static function and(string $left, string $right): string
    {
        return match (true) {
            $left === 'TRUE' => $right,
            $right === 'TRUE' => $left,
            $left === 'FALSE' => 'FALSE',
            default => self::wrap($left) . ' /\ ' . self::wrap($right),
        };
    }

    /** `$text + $offset`, computed when the text allows it. */
    public static function shift(string $text, int $offset): string
    {
        if (preg_match('/^-?\d+$/', $text) === 1) {
            return (string) ((int) $text + $offset);
        }
        if (preg_match('/^(\w+) ([+-]) (\d+)$/', $text, $match) === 1) {
            $total = ($match[2] === '-' ? -(int) $match[3] : (int) $match[3]) + $offset;
            return $total === 0 ? $match[1] : $match[1] . ($total < 0 ? ' - ' . -$total : " + {$total}");
        }
        return self::wrap($text) . ($offset < 0 ? ' - ' . -$offset : " + {$offset}");
    }

    /** Replaces a name in a text, strings aside. */
    public static function replaceName(string $text, string $name, string $value): string
    {
        return (string) preg_replace_callback(
            '/"(?:[^"\\\\]|\\\\.)*"|\(\*.*?\*\)|\w+/s',
            static fn (array $match) => $match[0] === $name ? $value : $match[0],
            $text,
        );
    }

    public static function countName(string $text, string $name): int
    {
        $count = 0;
        preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"|\(\*.*?\*\)|\w+/s', static function (array $match) use ($name, &$count): string {
            $count += $match[0] === $name ? 1 : 0;
            return '';
        }, $text);
        return $count;
    }
}
