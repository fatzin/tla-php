<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What PHP does and says when a program changes a part of a value: `$a['b']->c += 1`, `$a->b[]++`. */
final readonly class Places
{
    /** What a place is wanted for, and what PHP says when it is an offset of a string. */
    public const array OF_TEXT = [
        'array' => 'Cannot use string offset as an array',
        'object' => 'Cannot use string offset as an object',
        'reference' => 'Cannot create references to/from string offsets',
        'operator' => 'Cannot use assign-op operators with string offsets',
        'step' => 'Cannot increment/decrement string offsets',
        'unset' => 'Cannot unset string offsets',
    ];

    public function __construct(private Interpreter $interpreter) {}

    /**
     * The key of an item, which is there afterwards, or null when an error handler of the program has changed the array meanwhile.
     *
     * @param array<int|string, mixed> $base
     * @param bool $reads whether the program reads the item too, and hears that there is none
     */
    public function makeKey(mixed &$base, mixed $key, bool $isNew, bool $reads): int|string|null
    {
        $before = $base;
        if ($isNew) {
            try {
                $base[] = null;
            } catch (\Error $error) {
                throw $this->interpreter->translate($error);
            }
            return array_key_last($base);
        }
        $key = $this->interpreter->toKey($key);
        if (!is_int($key)) {
            $wanted = [$key => 0];
            $key = array_key_first($wanted);
        }
        if ($base !== $before) {
            return null;
        }
        if (!array_key_exists($key, $base)) {
            if ($reads) {
                $this->interpreter->warn(is_int($key) ? "Undefined array key {$key}" : "Undefined array key \"{$key}\"");
                if ($base !== $before) {
                    return null;
                }
            }
            unset($before);
            $base[$key] = null;
        }
        return $key;
    }

    /** What PHP says of an offset of a string that is used as a place. */
    public function refuseText(mixed $key, bool $isNew, string $use): Thrown
    {
        if ($isNew) {
            return $this->interpreter->error('Error', '[] operator not supported for strings');
        }
        if (is_string($key)) {
            if (preg_match('/^\s*[+-]?\d+(?!\d|\.|[eE][+-]?\d)/', $key) !== 1) {
                return $this->interpreter->error('TypeError', 'Cannot access offset of type string on string');
            }
            if (!is_numeric($key)) {
                $this->interpreter->warn("Illegal string offset \"{$key}\"");
            }
        } elseif ($key === null || is_bool($key) || is_float($key)) {
            $this->interpreter->warn('String offset cast occurred');
        } elseif (!is_int($key)) {
            $this->interpreter->toKey($key, 'on string');
        }
        return $this->interpreter->error('Error', self::OF_TEXT[$use]);
    }
}
