<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * Which exceptions of a method are a bug. An exception is one of its answers,
 * but an Error of PHP, such as a TypeError or a division by zero, is a mistake
 * in the code unless `@throws` names it. `@throws void` or `@throws never`
 * says that nothing at all may be thrown.
 */
final readonly class Throws
{
    /** @param list<string> $declared full names */
    private function __construct(private array $declared, private bool $isNever)
    {
    }

    /** @param \Closure(string): string $resolve gives the full name of a class as the file of the comment names it */
    public static function read(?string $comment, \Closure $resolve): self
    {
        $declared = [];
        $isNever = false;
        preg_match_all('/@(?:phpstan-|psalm-)?throws\s+(\\\\?[\w\\\\\x80-\xff]+(?:\s*\|\s*\\\\?[\w\\\\\x80-\xff]+)*)/', $comment ?? '', $matches);
        foreach ($matches[1] as $types) {
            foreach (preg_split('/\s*\|\s*/', $types) ?: [] as $type) {
                if (in_array(strtolower($type), ['void', 'never'], true)) {
                    $isNever = true;
                } else {
                    $declared[] = $resolve($type);
                }
            }
        }
        return new self($declared, $isNever && $declared === []);
    }

    /**
     * Why it is wrong that this leaves the method, or null when it is not.
     *
     * @param \Closure(string): bool $isA whether the exception is of a class
     */
    public function judge(\Closure $isA): ?string
    {
        if ($this->isNever) {
            return ', though the PHPDoc of the method says that it throws nothing';
        }
        if (!$isA('Error')) {
            return null;
        }
        foreach ($this->declared as $name) {
            if ($isA($name)) {
                return null;
            }
        }
        return '';
    }
}
