<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

enum OrderStatus: string
{
    public const self INITIAL = self::Draft;

    case Draft = 'draft';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Cancelled = 'cancelled';

    public function canBecome(self $next): bool
    {
        return match ($this) {
            self::Draft => $next === self::Paid || $next === self::Cancelled,
            self::Paid => in_array($next, [self::Shipped, self::Cancelled], true),
            self::Shipped, self::Cancelled => false,
        };
    }

    public function isFinal(): bool
    {
        return !$this->canBecome(self::Shipped) && $this !== self::Draft;
    }
}
