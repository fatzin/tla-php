<?php

// What a function reads of its caller, as once() of Laravel does.
function whose(): ?object { return debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2)[1]['object'] ?? null; }
function plain(): array { return array_keys(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]); }
final class Memo
{
    private static ?WeakMap $kept = null;
    public function __construct(private int $number) {}
    public function get(): int { self::$kept ??= new WeakMap(); return self::$kept[whose()] ??= $this->number; }
    public static function none(): ?object { return whose(); }
    public function keys(): array { return plain(); }
}
$a = new Memo(1);
$b = new Memo(2);
var_dump([$a->get(), $b->get(), $a->get()], Memo::none(), $a->keys(), class_exists(false));
