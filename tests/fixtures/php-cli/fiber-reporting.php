<?php

// Each fiber has its own level of errors: an @ counts only in the one where it is written.
function noisy(string $name): void
{
    trigger_error("{$name} before", E_USER_WARNING);
    Fiber::suspend();
    trigger_error("{$name} after", E_USER_WARNING);
}

$quiet = new Fiber(function (): void {
    @noisy('quiet');
    trigger_error('quiet again', E_USER_NOTICE);
});
$quiet->start();
trigger_error('main 1', E_USER_WARNING);

$loud = @new Fiber(fn () => noisy('loud'));
@$loud->start();
trigger_error('main 2', E_USER_WARNING);

$quiet->resume();
@$loud->resume();
trigger_error('main 3', E_USER_WARNING);

error_reporting(E_ALL);
$level = new Fiber(function (): void {
    var_dump(error_reporting() === E_ALL);
    error_reporting(E_ALL & ~E_USER_NOTICE);
    Fiber::suspend();
    var_dump(error_reporting() === E_ALL);
    trigger_error('hidden', E_USER_NOTICE);
});
@$level->start();
var_dump(error_reporting() === E_ALL, (int) ini_get('error_reporting') === (E_ALL & ~E_USER_NOTICE));
trigger_error('shown', E_USER_NOTICE);
$level->resume();
var_dump(error_reporting() === E_ALL);

$inner = new Fiber(function (): void {
    $fiber = new Fiber(function (): void { @noisy('deep'); });
    @$fiber->start();
    trigger_error('between', E_USER_WARNING);
    Fiber::suspend();
    @$fiber->resume();
});
$inner->start();
$inner->resume();
trigger_error('end', E_USER_WARNING);
