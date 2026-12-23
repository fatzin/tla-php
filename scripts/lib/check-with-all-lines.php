<?php

declare(strict_types=1);

/* `tla check`, with a line of -coverage for every expression; for compare-with-tlc.php. */

require __DIR__ . '/../../vendor/autoload.php';

TlaPhp\Check\CoverageNode::$isShort = false;
exit((new TlaPhp\Cli\Application(STDOUT, STDERR))->run(array_slice($argv, 1)));
