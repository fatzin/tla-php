<?php

/** Libraries ask everywhere whether they run in a fiber, as Monolog does for each record. */
function main(): void
{
    var_dump(Fiber::getCurrent());
    try {
        Fiber::suspend(1);
    } catch (FiberError $e) {
        echo $e->getMessage(), "\n";
    }
}
