<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Support\Fluent;
use TlaPhp\Php\Attribute\{Invariant, Values};

/**
 * Illuminate\Support\Fluent of the framework has set(), fill(), scope() and more (src/Illuminate/Support/Fluent.php);
 * stubs/laravel.php has a smaller class of the same name, and it wins over the real file.
 */
final class FluentCheck extends Fluent
{
    public function put(#[Values('a', 'b')] string $key): void
    {
        $this->set($key, 1);
    }

    #[Invariant]
    public function fine(): bool
    {
        return true;
    }
}
