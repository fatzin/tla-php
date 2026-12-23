<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

/** A text in a state that seems to be made of a case of a symmetric enum. */
final class MadeOfCase extends \Exception
{
    public function __construct(public readonly string $text, public readonly string $part)
    {
        parent::__construct("'{$text}' has '{$part}' in it");
    }
}
