<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Config\ConfigParser;
use TlaPhp\Config\ConfigValue;
use TlaPhp\Config\ConstantOverride;
use TlaPhp\Config\ConfigValueKind;
use TlaPhp\Config\ModelConfig;
use TlaPhp\Error\TlaAssumptionError;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Parser;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * A root module with its configuration: the constants are fixed, and
 * expressions can be evaluated in its scope.
 */
final class Model
{
    public readonly Scope $root;
    public readonly Evaluator $evaluator;
    private readonly ModuleLoader $loader;
    /** @var array<string, Value|OperatorValue> */
    private array $constants = [];

    /**
     * @param list<string> $searchPaths directories to look for extended and instantiated modules in
     * @param \Closure(string): void|null $output where Print and PrintT write
     */
    public function __construct(
        public readonly Module $module,
        public readonly ?ModelConfig $config,
        array $searchPaths = [],
        ?\Closure $output = null,
        bool $withProofs = false,
        /** Where the parts of the modules start and end, when they were read with it. */
        public readonly ?Extents $extents = null,
        /** The text of the module's file, which may hold more modules. */
        string $source = '',
    ) {
        $this->evaluator = new Evaluator($output ?? function (string $_text): void {});
        $this->loader = new ModuleLoader($searchPaths, $withProofs, $extents);
        $this->loader->addModule($module);
        $this->loader->addFile($source, $module->span->file);
        (new NameChecker($this->loader))->check($module);
        $this->root = new Scope($module->name, null, $this);
        $this->loader->populate($this->root, $module);
        if ($config !== null) {
            $this->applyConfig($config);
        }
    }

    /**
     * Loads `Spec.tla` and, when it exists or is given, its `.cfg` file.
     *
     * @param \Closure(string): void|null $output
     */
    public static function load(string $path, ?string $configPath = null, ?\Closure $output = null, ?Extents $extents = null): self
    {
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new TlaConfigError("Cannot read {$path}");
        }
        $module = Parser::parseModule($source, $path, extents: $extents);
        $configPath ??= preg_replace('/\.tla$/', '.cfg', $path);
        $config = null;
        if ($configPath !== null && is_file($configPath) && !str_ends_with($configPath, '.tla')) {
            $config = ConfigParser::parse((string) file_get_contents($configPath), $configPath);
        } elseif (preg_match('/^-{4,}\s*CONFIG\s+\w+\s*-{4,}[ \t]*\n(.*?)^={4,}/ms', str_ends_with((string) $configPath, '.tla') ? (string) @file_get_contents((string) $configPath) : $source, $match, PREG_OFFSET_CAPTURE) === 1) {
            // Beside its modules, as in a trace exploration specification.
            $config = ConfigParser::parse($match[1][0], (string) $configPath);
        }
        return new self($module, $config, [dirname($path)], $output, extents: $extents, source: $source);
    }

    public function getLoader(): ModuleLoader
    {
        return $this->loader;
    }

    /** A constant's value. A constant without parameters replaced by a definition (`N <- Def`) is evaluated on first use. */
    public function getConstant(string $name, Span $span): Value|OperatorValue
    {
        $constant = $this->constants[$name]
            ?? throw new TlaEvaluationError("The constant parameter {$name} is not assigned a value by the configuration file.", $span);
        $entry = $this->root->entries[$name] ?? null;
        if ($constant instanceof OperatorValue && $entry instanceof DeclaredConstant && $entry->arity === 0) {
            $state = $this->evaluator->state;
            $next = $this->evaluator->next;
            $this->evaluator->setStates(null);
            try {
                $constant = $this->constants[$name] = $constant->call($this->evaluator, [], $span);
            } finally {
                $this->evaluator->setStates($state, $next);
            }
        }
        return $constant;
    }

    /** The value of a constant that was given one, or whose definition was already evaluated. */
    public function getKnownConstant(string $name): ?Value
    {
        $constant = $this->constants[$name] ?? null;
        return $constant instanceof Value ? $constant : null;
    }

    /** Reads an expression written in the module's scope, and checks its names. */
    public function parse(string $expression, string $source = '<expression>'): Expr
    {
        $expr = Parser::parseExpression($expression, $source);
        (new NameChecker($this->loader))->checkExpression($expr, $this->module);
        return $expr;
    }

    /** Evaluates an expression written in the module's scope, in the evaluator's current state. */
    public function evaluate(string $expression): Value
    {
        return $this->evaluator->evaluate(Parser::parseExpression($expression), $this->root);
    }

    /** @return list<string> */
    public function getVariables(): array
    {
        $variables = [];
        foreach ($this->root->entries as $name => $entry) {
            if ($entry instanceof DeclaredVariable && $entry->scope === $this->root) {
                $variables[] = $name;
            }
        }
        return $variables;
    }

    /** Evaluates every ASSUME, as TLC does before it starts. */
    public function checkAssumptions(): void
    {
        foreach ($this->root->assumptions as [$assumption, $scope]) {
            $name = 'Assumption' . ($assumption->name === null ? '' : " {$assumption->name}");
            try {
                $holds = $this->evaluator->evaluateBool($assumption->body, $scope);
            } catch (TlaEvaluationError $error) {
                throw new TlaAssumptionError("{$name} cannot be evaluated.\n{$error->getMessage()}", $assumption->span);
            }
            if (!$holds) {
                throw new TlaAssumptionError("{$name} is false.", $assumption->span);
            }
        }
    }

    private function applyConfig(ModelConfig $config): void
    {
        foreach ($config->constants as $override) {
            if ($override->module !== null) {
                $this->applyScoped($override);
                continue;
            }
            $entry = $this->root->entries[$override->name] ?? null;
            if ($entry === null) {
                // TLC accepts assignments to names the module does not have, such as `p1 = p1`.
                continue;
            }
            if ($override->replacement !== null) {
                $replacement = $this->root->entries[$override->replacement]
                    ?? throw new TlaConfigError("The configuration replaces {$override->name} by {$override->replacement}, which is not defined");
                if ($entry instanceof DeclaredConstant) {
                    $this->constants[$override->name] = new EntryOperator($override->replacement, $replacement);
                } else {
                    $this->root->entries[$override->name] = $replacement;
                    $this->evaluator->overrides[Evaluator::identity($entry)] = $replacement;
                    $this->evaluator->invalidateResolutions();
                }
                continue;
            }
            $value = $this->toValue($override->value ?? throw new \LogicException('constant without value'));
            if ($entry instanceof DeclaredConstant) {
                $this->constants[$override->name] = $value;
            } else {
                $replacement = new BuiltinOperator($override->name, 0, fn () => $value);
                $this->root->entries[$override->name] = $replacement;
                $this->evaluator->overrides[Evaluator::identity($entry)] = $replacement;
                $this->evaluator->invalidateResolutions();
            }
        }
        foreach ($this->root->entries as $name => $entry) {
            if ($entry instanceof DeclaredConstant && $entry->scope === $this->root && !isset($this->constants[$name])) {
                throw new TlaConfigError("The constant parameter {$name} is not assigned a value by the configuration file.");
            }
        }
    }

    /** `N = [Mod]v` and `N <- [Mod]Def`: N as module Mod sees it; the value or Def comes from the root module. */
    private function applyScoped(ConstantOverride $override): void
    {
        $module = (string) $override->module;
        $scope = new Scope($module, null);
        $this->loader->populate($scope, $this->loader->getModule($module, $this->module->span));
        $entry = $scope->entries[$override->name]
            ?? throw new TlaConfigError("The configuration gives {$override->name} in module {$module}, which does not declare or define it");
        if ($override->replacement !== null) {
            $definition = $this->root->entries[$override->replacement]
                ?? throw new TlaConfigError("The configuration replaces {$override->name} by {$override->replacement}, which is not defined");
            $replacement = new EntryOperator($override->replacement, $definition);
        } else {
            $replacement = $this->toValue($override->value ?? throw new \LogicException('constant without value'));
        }
        if ($entry instanceof DeclaredConstant) {
            $this->evaluator->scopedConstants[$module][$override->name] = $replacement;
            return;
        }
        $this->evaluator->scopedOverrides[Evaluator::definitionIdentity($entry)] = $replacement instanceof EntryOperator
            ? $replacement->entry
            : new BuiltinOperator($override->name, 0, fn () => $replacement);
        $this->evaluator->invalidateResolutions();
    }

    private function toValue(ConfigValue $value): Value
    {
        return match ($value->kind) {
            ConfigValueKind::Int => IntValue::of((int) $value->value),
            ConfigValueKind::String => new StringValue((string) $value->value),
            ConfigValueKind::Bool => BoolValue::of((bool) $value->value),
            ConfigValueKind::Model => new ModelValue((string) $value->value),
            ConfigValueKind::Set => Values::makeSet(array_map($this->toValue(...), (array) $value->value)),
            ConfigValueKind::Tuple => new TupleValue(array_map($this->toValue(...), (array) $value->value)),
        };
    }
}
