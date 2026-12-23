<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * An enum whose cases may change places, such as users who all have the same
 * rights: states that only differ in who is who are looked at once. It is your
 * promise that no code singles out a case, or depends on the order of an array
 * that has the values of the cases as keys.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Symmetric
{
}
