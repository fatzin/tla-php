<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * The call was wrong, and nothing was checked: an option with a value that it cannot have, or one that is not for
 * what the file has. It is what the command line ends with 1 for.
 *
 * @api
 */
final class InvalidOptions extends \InvalidArgumentException
{
}
