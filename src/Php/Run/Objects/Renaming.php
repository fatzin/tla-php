<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

/** One way for the cases of symmetric enums to change places. */
final readonly class Renaming
{
    /**
     * @param array<string, string> $cases the new name of each `Enum::Case`
     * @param array<string, string> $texts the new text for each name and value of a case
     */
    public function __construct(private array $cases, private array $texts)
    {
    }

    public function join(self $other): self
    {
        return new self($this->cases + $other->cases, $this->texts + $other->texts);
    }

    public function renameCase(string $name): string
    {
        return $this->cases[$name] ?? $name;
    }

    /**
     * The text to write for another, or null when it has nothing to do with a case.
     *
     * @throws MadeOfCase when it has one inside, as in "user:$id", where it cannot be exchanged
     */
    public function renameText(string $text): ?string
    {
        if (isset($this->texts[$text])) {
            return $this->texts[$text];
        }
        foreach ($this->texts as $part => $_) {
            if (stripos($text, (string) $part) !== false) {
                throw new MadeOfCase($text, (string) $part);
            }
        }
        return null;
    }
}
