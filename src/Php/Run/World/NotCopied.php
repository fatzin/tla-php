<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** Something of a process that the host cannot copy, so that the process has to be run again from the start. */
final class NotCopied extends \Exception
{
}
