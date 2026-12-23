<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * What a scenario gives where a constructor asks for an interface, or for a
 * parameter by name: `#[Bind(PaymentGateway::class, FakeGateway::class)]`,
 * `#[Bind('$currency', 'BRL')]`.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class Bind
{
    public function __construct(public string $wanted, public mixed $given)
    {
    }
}
