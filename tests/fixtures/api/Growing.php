<?php

declare(strict_types=1);

namespace Api\Fixtures;

/** It grows for ever, so a check of it never ends by itself, and says so first. */
final class Growing
{
    private int $size = 0;

    public function grow(): void
    {
        $this->size++;
    }
}
