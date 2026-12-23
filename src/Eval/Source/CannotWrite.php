<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

/** Thrown inside ActionWriter at an action that is left to the steps of StateGenerator. */
final class CannotWrite extends \Exception
{
}
