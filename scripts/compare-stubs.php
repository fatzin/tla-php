<?php

declare(strict_types=1);

// Compares the stand-ins in stubs/ with the source of a framework that is on disk:
// the names of methods, their parameters and their defaults. Reads, never runs.
//
//     php scripts/compare-stubs.php stubs/laravel.php path/to/laravel/src [more/source ...]

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

require __DIR__ . '/../vendor/autoload.php';

[, $stub] = $argv;
$roots = array_slice($argv, 2);
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$printer = new Standard();

/** @return array<string, Stmt\ClassLike> */
$read = static function (string $file) use ($parser): array {
    $traverser = new NodeTraverser(new NameResolver());
    $classes = [];
    foreach ((new NodeFinder())->findInstanceOf($traverser->traverse($parser->parse((string) file_get_contents($file)) ?? []), Stmt\ClassLike::class) as $class) {
        if ($class->namespacedName !== null) {
            $classes[$class->namespacedName->toString()] = $class;
        }
    }
    return $classes;
};

$files = [];
foreach ($roots as $root) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), '/Tests/')) {
            $files[$file->getBasename('.php')][] = $file->getPathname();
        }
    }
}
$real = [];
$find = static function (string $name) use (&$real, $files, $read): ?Stmt\ClassLike {
    $short = substr($name, (int) strrpos("\\{$name}", '\\'));
    if (!array_key_exists($name, $real)) {
        $real[$name] = null;
        foreach ($files[$short] ?? [] as $file) {
            $real = $read($file) + $real;
            foreach ($read($file) as $one => $class) {
                $real[$one] = $class;
            }
            if ($real[$name] !== null) {
                break;
            }
        }
    }
    return $real[$name];
};
/** @return array{?Stmt\ClassMethod, bool} the method, and whether something above is not on disk */
$method = static function (string $class, string $name) use (&$method, $find): array {
    $node = $find($class);
    if ($node === null) {
        return [null, true];
    }
    $own = $node->getMethod($name);
    if ($own !== null) {
        return [$own, false];
    }
    $isUnknown = false;
    $parents = $node instanceof Stmt\Class_ ? [$node->extends, ...$node->implements] : ($node instanceof Stmt\Interface_ ? $node->extends : []);
    foreach ([...array_merge(...array_map(static fn (Stmt\TraitUse $use) => $use->traits, $node->getTraitUses())), ...array_filter($parents)] as $parent) {
        [$found, $unknown] = $method($parent->toString(), $name);
        if ($found !== null) {
            return [$found, false];
        }
        $isUnknown = $isUnknown || $unknown;
    }
    return [null, $isUnknown];
};

$counts = ['classes' => 0, 'not on disk' => 0, 'methods' => 0];
foreach ($read($stub) as $name => $class) {
    if (str_contains($name, 'Modelled') || $class instanceof Stmt\Trait_ && $find($name) === null) {
        continue;
    }
    if ($find($name) === null) {
        $counts['not on disk']++;
        echo "{$name}: not on disk\n";
        continue;
    }
    $counts['classes']++;
    $internal = [];
    foreach ($class->getConstants() as $constants) {
        foreach ($constants->consts as $constant) {
            if ($constant->name->toString() === 'INTERNAL' && $constant->value instanceof Node\Expr\Array_) {
                $internal = array_map(static fn (Node\ArrayItem $item) => $item->value->value, $constant->value->items);
            }
        }
    }
    foreach ($class->getMethods() as $mine) {
        $label = "{$name}::{$mine->name}()";
        if ($mine->isPrivate() || in_array($mine->name->toString(), $internal, true) || str_ends_with((string) $mine->name, '_') || in_array($mine->name->toString(), ['__call', '__callStatic', '__destruct'], true)) {
            continue;
        }
        $counts['methods']++;
        [$theirs, $isUnknown] = $method($name, $mine->name->toString());
        if ($theirs === null) {
            [$magic] = $method($name, $mine->isStatic() ? '__callStatic' : '__call');
            if ($mine->name->toString() !== '__construct') {
                echo $isUnknown ? "{$label}: not found, but a parent is not on disk\n" : "{$label}: does not exist" . ($magic === null ? '' : ' (there is ' . $magic->name . ')') . "\n";
            }
            continue;
        }
        $show = static fn (Node\Param $param) => ($param->variadic ? '...' : '') . '$' . $param->var->name . ($param->default === null ? '' : ' = ' . strtolower($printer->prettyPrintExpr($param->default)));
        $a = array_map($show, $mine->params);
        $b = array_map($show, $theirs->params);
        if ($a !== $b && ($mine->name->toString() !== '__construct' || array_slice($b, 0, count($a)) !== $a)) {
            echo "{$label}: (" . implode(', ', $a) . ') is (' . implode(', ', $b) . ")\n";
        }
        if ($mine->isStatic() !== $theirs->isStatic()) {
            echo "{$label}: static on one side only\n";
        }
    }
}
fwrite(STDERR, json_encode($counts) . "\n");
