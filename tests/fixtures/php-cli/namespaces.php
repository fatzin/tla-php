<?php

declare(strict_types=1);

namespace App\Text;

require __DIR__ . '/included/functions.php';

use function App\Included\double;

echo __NAMESPACE__, ' ', double(4), ' ', \App\Included\FACTOR, "\n";
