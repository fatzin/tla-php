<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * Reads the types of PHPDoc tags that the translation can use: scalars,
 * `int<0, 5>`, literals, enums and their cases, `list<T>`, `array<K, V>`, and
 * unions of these with null. Any other type is null.
 */
final class DocTypeParser
{
    private int $offset = 0;

    /** @param \Closure(string): ?ClassInfo $findEnum resolves a name as the file that contains the PHPDoc does */
    private function __construct(private readonly string $text, private readonly \Closure $findEnum)
    {
    }

    /**
     * The text after `@param`, `@var` or `@return`; the type ends at the first
     * space outside brackets.
     *
     * @param \Closure(string): ?ClassInfo $findEnum
     */
    public static function parse(string $text, \Closure $findEnum): ?Type
    {
        $parser = new self($text, $findEnum);
        try {
            $type = $parser->readUnion();
        } catch (\UnexpectedValueException) {
            return null;
        }
        $rest = substr($text, $parser->offset);
        return $rest === '' || ctype_space($rest[0]) ? $type : null;
    }

    /**
     * The type text of a tag in a doc comment, by the variable it names or, for
     * `@var` and `@return`, the first one.
     */
    public static function findTag(?string $comment, string $tag, ?string $variable = null): ?string
    {
        if ($comment === null) {
            return null;
        }
        $comment = (string) preg_replace(['~^/\*\*|\*/$~', '~^[ \t]*\*[ \t]?~m'], '', $comment);
        foreach (["@phpstan-{$tag}", "@psalm-{$tag}", "@{$tag}"] as $name) {
            foreach (preg_split('/^\s*(?=@)/m', $comment) ?: [] as $block) {
                if (preg_match('/^' . preg_quote($name, '/') . '\s+(.*)$/s', trim($block), $match) !== 1) {
                    continue;
                }
                if ($variable === null || preg_match('/^[^$]*\$' . preg_quote($variable, '/') . '(?![\w\x80-\xff])/', $match[1]) === 1) {
                    return $match[1];
                }
            }
        }
        return null;
    }

    private function readUnion(): Type
    {
        $types = [$this->readOne()];
        while ($this->match('/\G\s*\|\s*/') !== null) {
            $types[] = $this->readOne();
        }
        $nullable = false;
        $union = null;
        foreach ($types as $type) {
            $nullable = $nullable || $type->nullable;
            if ($type->kind !== Kind::Null) {
                $union = $union === null ? $type : $this->unite($union, $type);
            }
        }
        return $union === null ? Type::of(Kind::Null) : $union->withNullable($nullable);
    }

    private function unite(Type $left, Type $right): Type
    {
        if ($left->kind !== $right->kind || $left->enum !== $right->enum || $left->values === null || $right->values === null) {
            throw new \UnexpectedValueException();
        }
        return new Type($left->kind, enum: $left->enum, values: array_values(array_unique([...$left->values, ...$right->values], SORT_REGULAR)));
    }

    private function readOne(): Type
    {
        if ($this->accept('?')) {
            return $this->readOne()->withNullable(true);
        }
        if ($this->accept('(')) {
            $type = $this->readUnion();
            $this->expect(')');
            return $type;
        }
        $integer = $this->match('/\G-?\d+(?![\w\x80-\xff])/');
        if ($integer !== null) {
            return new Type(Kind::Int, values: [(int) $integer]);
        }
        $string = $this->match('/\G(\'[^\'\\\\]*\'|"[^"\\\\]*")/');
        if ($string !== null) {
            return new Type(Kind::String, values: [substr($string, 1, -1)]);
        }
        $name = $this->match('/\G\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff\\\\-]*/') ?? throw new \UnexpectedValueException();
        return match (strtolower($name)) {
            'int', 'integer' => $this->readRange(),
            'positive-int' => new Type(Kind::Int, min: 1),
            'non-negative-int' => new Type(Kind::Int, min: 0),
            'negative-int' => new Type(Kind::Int, max: -1),
            'non-positive-int' => new Type(Kind::Int, max: 0),
            'bool', 'boolean' => Type::of(Kind::Bool),
            'string' => Type::of(Kind::String),
            'non-empty-string' => new Type(Kind::String, nonEmpty: true),
            'null' => Type::of(Kind::Null),
            'list' => $this->readList(false),
            'non-empty-list' => $this->readList(true),
            'array' => $this->readMap(false),
            'non-empty-array' => $this->readMap(true),
            default => $this->readEnum($name),
        };
    }

    private function readRange(): Type
    {
        if (!$this->accept('<')) {
            return Type::of(Kind::Int);
        }
        $bounds = [];
        foreach (['min', 'max'] as $index => $unbounded) {
            if ($index === 1) {
                $this->expect(',');
            }
            $this->match('/\G\s+/');
            $bound = $this->match('/\G(-?\d+|min|max)/') ?? throw new \UnexpectedValueException();
            if (!is_numeric($bound) && $bound !== $unbounded) {
                throw new \UnexpectedValueException();
            }
            $bounds[] = $bound === $unbounded ? null : (int) $bound;
        }
        $this->expect('>');
        return new Type(Kind::Int, min: $bounds[0], max: $bounds[1]);
    }

    private function readList(bool $nonEmpty): Type
    {
        $this->expect('<');
        $value = $this->readArgument();
        $this->expect('>');
        return new Type(Kind::List, value: $value, nonEmpty: $nonEmpty);
    }

    /** `array<T>` and `T[]` do not say whether the keys are 0..n-1, so only `array<K, V>` is read. */
    private function readMap(bool $nonEmpty): Type
    {
        $this->expect('<');
        $key = $this->readArgument();
        $this->expect(',');
        $value = $this->readArgument();
        $this->expect('>');
        if ($key->nullable || ($key->kind !== Kind::Int && $key->kind !== Kind::String)) {
            throw new \UnexpectedValueException();
        }
        return new Type(Kind::Map, key: $key, value: $value, nonEmpty: $nonEmpty);
    }

    private function readArgument(): Type
    {
        $this->match('/\G\s+/');
        $type = $this->readUnion();
        $this->match('/\G\s+/');
        return $type;
    }

    private function readEnum(string $name): Type
    {
        $enum = ($this->findEnum)($name) ?? throw new \UnexpectedValueException();
        if ($this->match('/\G::/') === null) {
            return Type::enum($enum);
        }
        $case = $this->match('/\G[\w\x80-\xff]+/');
        if ($case === null || !array_key_exists($case, $enum->cases)) {
            throw new \UnexpectedValueException();
        }
        return new Type(Kind::Enum, enum: $enum, values: [$case]);
    }

    private function accept(string $symbol): bool
    {
        return $this->match('/\G' . preg_quote($symbol, '/') . '/') !== null;
    }

    private function expect(string $symbol): void
    {
        if (!$this->accept($symbol)) {
            throw new \UnexpectedValueException();
        }
    }

    private function match(string $pattern): ?string
    {
        if (preg_match($pattern, $this->text, $match, 0, $this->offset) !== 1) {
            return null;
        }
        $this->offset += strlen($match[0]);
        return $match[0];
    }
}
