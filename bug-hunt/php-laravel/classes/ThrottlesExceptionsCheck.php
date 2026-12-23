<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Queue\Middleware\ThrottlesExceptions;
use TlaPhp\Php\Attribute\{Invariant, Range};

/** The real ThrottlesExceptions middleware (Queue/Middleware/ThrottlesExceptions.php), constructed with its documented arguments. */
final class ThrottlesExceptionsCheck extends ThrottlesExceptions
{
    public function __construct()
    {
        parent::__construct(2, 10);
    }

    #[Invariant]
    public function maxAttemptsIsPositive(): bool
    {
        return $this->maxAttempts > 0;
    }
}
