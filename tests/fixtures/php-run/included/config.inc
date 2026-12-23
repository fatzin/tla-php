<?php

namespace Including;

$added = strtoupper($name);
if ($added === 'X') {
    return ['name' => "{$name}!", 'double' => fn (int $n) => $n * 2];
}

return [];
