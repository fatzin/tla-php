<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Error\TlaError;

/** Everything that keeps a class from being translated, at most one error per member. */
final class TranslationFailure extends TlaError
{
    /** @param non-empty-list<PhpSourceError> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode("\n", array_map(static fn (PhpSourceError $error) => $error->getMessage(), $errors)));
    }

    public function getExitCode(): int
    {
        return $this->errors[0]->getExitCode();
    }
}
