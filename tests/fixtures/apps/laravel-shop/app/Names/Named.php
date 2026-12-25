<?php

namespace App\Names;

interface Named
{
    public function name(): string;
}

// The name that it had before, as packages keep it.
if (!interface_exists(\App\OldNames\Named::class, false)) {
    class_alias(Named::class, \App\OldNames\Named::class);
}
