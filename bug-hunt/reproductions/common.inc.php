<?php
// Shared by laravel.php and symfony.php.

/** One finding: the scenario that goes wrong, and a control that differs in the one thing that matters. */
function finding(string $id, string $what, callable $run): void
{
    global $argv;
    if (isset($argv[1]) && !str_contains($id, $argv[1])) {
        return;
    }
    echo "\n{$id}  {$what}\n";
    try {
        foreach ($run() as $line => $value) {
            printf("  %-74s %s\n", $line, is_string($value) ? $value : json_encode($value));
        }
    } catch (\Throwable $e) {
        printf("  SCRIPT FAILED: %s: %s (%s:%d)\n", $e::class, $e->getMessage(), basename($e->getFile()), $e->getLine());
    }
}

/** Runs processes (as fibers) in the order given: each turn runs one until its next pause(). */
function interleave(array $processes, array $order): array
{
    $fibers = $results = [];
    foreach ($processes as $name => $body) {
        $fibers[$name] = new Fiber(function () use ($name, $body, &$results) { $results[$name] = $body(); });
    }
    $turn = function (string $name) use ($fibers) {
        $fiber = $fibers[$name];
        $fiber->isStarted() ? ($fiber->isTerminated() || $fiber->resume()) : $fiber->start();
    };
    array_map($turn, $order);
    foreach ($fibers as $name => $fiber) {
        while (!$fiber->isTerminated()) { $turn($name); }
    }
    return $results;
}

/** A point where another process may run. Does nothing outside interleave(). */
function pause(): void
{
    if (Fiber::getCurrent()) { Fiber::suspend(); }
}
