<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\ConstantDecl;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\Instance;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Ast\NestedModule;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\VariableDecl;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Parser;
use TlaPhp\Syntax\Span;

/**
 * Finds modules and fills scopes with their definitions.
 *
 * Standard modules (Naturals, Sequences, TLC, ...) are built in, as TLC
 * overrides them in Java. Other modules are read from the search directories.
 * Last come the modules that TLA-PHP bundles: the community modules and the
 * proof library, as their authors wrote them, some operators with a version in
 * PHP (see BundledOverrides).
 */
final class ModuleLoader
{
    private const array BUNDLED = ['community', 'tlaps', 'standard'];

    /** @var array<string, Module> */
    private array $modules = [];
    /** @var array<string, array{string, int}> file and line, from 0, of the modules after the first one of the file */
    private array $inFile = [];
    /** @var list<string> the lines of that file */
    private array $lines = [];

    /**
     * @param list<string> $searchPaths
     * @param bool $withProofs whether to read the proofs too, and keep theorems in Scope::$theorems
     * @param Extents|null $extents receives where the parts of each module start and end
     */
    public function __construct(private readonly array $searchPaths, private readonly bool $withProofs = false, private readonly ?Extents $extents = null)
    {
    }

    public function addModule(Module $module): void
    {
        $this->modules[$module->name] = $module;
    }

    /**
     * Modules after the first of a file can be used too, when no file has their
     * name. TLC writes its trace exploration specifications this way.
     */
    public function addFile(string $source, string $path): void
    {
        $lines = explode("\n", $source);
        $depth = 0;
        foreach ($lines as $number => $line) {
            if (preg_match('/^\s*-{4,}\s*MODULE\s+(\w+)\s*-{4,}/', $line, $match) === 1) {
                if ($depth++ === 0 && $this->modules !== [] && !isset($this->modules[$match[1]])) {
                    $this->inFile[$match[1]] = [$path, $number];
                }
            } elseif ($depth > 0 && preg_match('/^\s*={4,}/', $line) === 1) {
                $depth--;
            }
        }
        $this->lines = $this->inFile === [] ? [] : $lines;
    }

    /** @return array<string, Module> those read so far, by name */
    public function getModules(): array
    {
        return $this->modules;
    }

    public function getModule(string $name, Span $span): Module
    {
        if (isset($this->modules[$name])) {
            return $this->modules[$name];
        }
        foreach ($this->searchPaths as $directory) {
            $path = rtrim($directory, '/') . "/{$name}.tla";
            if (is_file($path)) {
                $module = Parser::parseModule((string) file_get_contents($path), $path, $this->withProofs, $this->extents);
                if ($module->name !== $name) {
                    throw new TlaSyntaxError("{$path} holds module {$module->name}, not {$name}", $module->span);
                }
                return $this->modules[$name] = $module;
            }
        }
        if (isset($this->inFile[$name])) {
            [$path, $number] = $this->inFile[$name];
            // Empty lines in the place of the modules before it keep the line numbers.
            return $this->modules[$name] = Parser::parseModule(str_repeat("\n", $number) . implode("\n", array_slice($this->lines, $number)), $path, $this->withProofs, $this->extents);
        }
        foreach (self::BUNDLED as $directory) {
            $path = dirname(__DIR__, 2) . "/modules/{$directory}/{$name}.tla";
            if (is_file($path)) {
                return $this->modules[$name] = Parser::parseModule((string) file_get_contents($path), $path, $this->withProofs)->asBundled();
            }
        }
        throw new TlaSyntaxError("Cannot find module {$name}", $span);
    }

    public function populate(Scope $scope, Module $module): void
    {
        if (isset($scope->modules[$module->name])) {
            return;
        }
        $scope->modules[$module->name] = true;
        foreach ($module->extends as $name) {
            $this->extend($scope, $name, $module->span);
        }
        $this->define($scope, $scope, $module);
    }

    /**
     * Adds what a module defines to a scope. Constants and variables belong to
     * `$owner`, which is another scope for an extended module with LOCAL
     * definitions; see extend.
     */
    private function define(Scope $scope, Scope $owner, Module $module): void
    {
        foreach ($module->units as $unit) {
            $overridden = $module->isBundled && !$this->withProofs && ($unit instanceof OperatorDef || $unit instanceof FunctionDef)
                ? BundledOverrides::get($module->name, $unit->name)
                : null;
            if ($overridden !== null) {
                $scope->entries[$unit->name] = $overridden;
                continue;
            }
            switch ($unit::class) {
                case ConstantDecl::class:
                    foreach ($unit->constants as $constant) {
                        $scope->entries[$constant->name] = new DeclaredConstant($constant->name, $constant->arity, $owner);
                    }
                    break;
                case VariableDecl::class:
                    foreach ($unit->names as $name) {
                        $scope->entries[$name] = new DeclaredVariable($name, $owner);
                    }
                    break;
                case OperatorDef::class:
                    $scope->entries[$unit->name] = new DefinedOperator($unit, $scope);
                    break;
                case FunctionDef::class:
                    $scope->entries[$unit->name] = new DefinedFunction($unit, $scope);
                    break;
                case NestedModule::class:
                    $scope->nested[$unit->module->name] = [$unit->module, $scope];
                    break;
                case Instance::class:
                    if ($unit->name !== null) {
                        $scope->entries[$unit->name] = new NamedInstance($unit, $scope);
                        break;
                    }
                    $child = $this->instantiate($unit, $scope, []);
                    foreach ($child->entries as $name => $entry) {
                        if (!$entry instanceof DeclaredConstant && !$entry instanceof DeclaredVariable
                            && !isset($child->locals[$name]) && !isset($scope->entries[$name])) {
                            $scope->entries[$name] = $entry;
                            if ($unit->isLocal) {
                                $scope->locals[$name] = true;
                            }
                        }
                    }
                    $scope->theorems += $child->theorems;
                    break;
                case Assume::class:
                    $owner->assumptions[] = [$unit, $scope];
                    if ($unit->name !== null) {
                        $scope->entries[$unit->name] = new DefinedOperator(new OperatorDef($unit->name, [], $unit->body, false, $unit->span), $scope);
                    }
                    break;
                case Theorem::class:
                    if ($this->withProofs) {
                        $scope->theorems[$unit->name ?? "{$unit->span}"] = [$unit, $scope];
                    }
                    if ($unit->name !== null && ($unit->sequent === null || $unit->sequent->assumptions === [])) {
                        $scope->entries[$unit->name] = new DefinedOperator(new OperatorDef($unit->name, [], $unit->body, false, $unit->span), $scope);
                    }
                    break;
            }
            if (($unit instanceof OperatorDef || $unit instanceof FunctionDef || $unit instanceof Instance) && $unit->isLocal && $unit->name !== null) {
                $scope->locals[$unit->name] = true;
            }
        }
    }

    private function extend(Scope $scope, string $name, Span $span): void
    {
        $builtins = StandardModules::get($name);
        if ($builtins !== null) {
            $scope->modules[$name] = true;
            foreach ($builtins as $symbol => $entry) {
                $scope->entries[$symbol] = $entry;
            }
            return;
        }
        $module = $scope->nested[$name][0] ?? $this->getModule($name, $span);
        if (!self::hasLocals($module)) {
            $this->populate($scope, $module);
            return;
        }
        if (isset($scope->modules[$name])) {
            return;
        }
        // Its definitions look names up in a scope of their own, which has the LOCAL ones.
        $scope->modules[$name] = true;
        foreach ($module->extends as $extended) {
            $this->extend($scope, $extended, $module->span);
        }
        $private = new Scope($name, $scope->parent, null);
        $private->extender = $scope;
        $private->entries = $scope->entries;
        $private->nested = $scope->nested;
        $this->define($private, $scope, $module);
        foreach ($private->entries as $symbol => $entry) {
            if (!isset($private->locals[$symbol])) {
                $scope->entries[$symbol] = $entry;
            }
        }
        $scope->nested = $private->nested;
        $scope->theorems += $private->theorems;
    }

    private static function hasLocals(Module $module): bool
    {
        foreach ($module->units as $unit) {
            if (($unit instanceof OperatorDef || $unit instanceof FunctionDef || $unit instanceof Instance) && $unit->isLocal) {
                return true;
            }
        }
        return false;
    }

    /**
     * A scope for `INSTANCE M WITH ...`, whose substitutions are evaluated in
     * `scope` with the instance's parameters bound in `locals`.
     *
     * @param array<string, mixed> $locals
     */
    public function instantiate(Instance $instance, Scope $scope, array $locals): Scope
    {
        $child = new Scope($instance->module, $scope);
        foreach ($instance->substitutions as $name => $expr) {
            $child->substitutions[$name] = new Substitution($expr, $scope, $locals);
        }
        foreach ($instance->params as $param) {
            // `I(x) == INSTANCE M` replaces the x of M by the parameter.
            $child->substitutions[$param->name] ??= new Substitution(new OpApply($param->name, [], [], $param->span), $scope, $locals);
        }
        [$module, $enclosing] = $scope->nested[$instance->module] ?? [null, null];
        if ($module === null) {
            $builtins = StandardModules::get($instance->module);
            if ($builtins !== null) {
                $child->entries = $builtins;
                return $child;
            }
            $module = $this->getModule($instance->module, $instance->span);
        } else {
            // A nested module sees the names around it, which an instance does not replace.
            $child->entries = $enclosing->entries;
            $child->nested = $enclosing->nested;
        }
        $this->populate($child, $module);
        foreach ($child->entries as $entry) {
            if (($entry instanceof DeclaredConstant || $entry instanceof DeclaredVariable) && $entry->scope === $child) {
                $child->isParametric = true;
                break;
            }
        }
        return $child;
    }
}
