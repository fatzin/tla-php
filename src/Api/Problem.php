<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * What is wrong, in a sentence, and the line it is about when there is one.
 *
 * @api
 */
final readonly class Problem
{
    /** @internal */
    public function __construct(public string $message, public ?string $file = null, public ?int $line = null)
    {
    }
}
