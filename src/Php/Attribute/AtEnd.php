<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/** A boolean method that must return true when every process has finished and the queues are empty. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class AtEnd
{
}
