<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Config\ConfigValue;
use TlaPhp\Config\ConfigValueKind;
use TlaPhp\Config\ConstantOverride;
use TlaPhp\Config\ModelConfig;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * A specification whose only behavior is a counterexample, to look at it with
 * other expressions (`-generateSpecTE`). It is one file with its modules and its
 * configuration, laid out as TLC's, so TLC reads it too:
 * `-config Spec_TTrace_1.tla Spec_TTrace_1.tla`.
 */
final class TraceSpecification
{
    /**
     * @param list<array<string, Value>> $states
     * @param int|null $back the state that the last one goes back to, from 1; its own number when it stutters
     * @param array<string, true> $declared the names that the specification defines or declares
     */
    public static function write(string $name, string $root, array $states, ?int $back, ModelConfig $config, array $declared): string
    {
        $variables = array_keys($states[0]);
        $models = self::modelsIn(array_filter(array_map(static fn (ConstantOverride $constant) => $constant->value, $config->constants)));
        ksort($models);
        $last = count($states);
        $isLasso = $back !== null && $back !== $last;
        $constants = [...array_map(strval(...), array_keys(array_diff_key($models, $declared))), ...($isLasso ? ['_TTraceLassoStart', '_TTraceLassoEnd'] : [])];
        $extends = "EXTENDS {$root}, Integers, Sequences, TLC, TLCExt, Toolbox" . ($constants === [] ? '' : ", {$root}_TEConstants");
        $each = static fn (string $format, string $separator = "\n"): string => implode($separator, array_map(static fn (string $variable) => str_replace('@', $variable, $format), $variables));
        $in = static fn (int $state): string => implode(' /\ ', array_map(static fn (string $variable, Value $value) => "{$variable} = (" . Values::format($value) . ')', $variables, $states[$state - 1]));
        [$property, $kind] = match (true) {
            $isLasso => ["_prop ==\n    ~(([]<>({$in($last)})) /\\ ([]<>({$in($back)})))", 'PROPERTY'],
            $back !== null => ["_prop ==\n    ~<>[]({$in($last)})", 'PROPERTY'],
            default => ["_inv ==\n    ~(TLCGet(\"level\") = Len(_TETrace) /\\ {$in($last)})", 'INVARIANT'],
        };
        $steps = "        /\\ \\/ /\\ j = i + 1\n              /\\ i = TLCGet(\"level\")\n" . ($isLasso ? "           \\/ /\\ i = _TTraceLassoEnd\n              /\\ j = _TTraceLassoStart\n" : '');
        $view = $isLasso ? "_view ==\n    <<{$each('@', ', ')}, IF TLCGet(\"level\") = _TTraceLassoEnd + 1 THEN _TTraceLassoStart ELSE TLCGet(\"level\")>>\n\n" : '';
        $trace = implode(",\n", array_map(static fn (array $state) => '    [' . implode(', ', array_map(static fn (string $variable, Value $value) => "{$variable} |-> " . Values::format($value), $variables, $state)) . ']', $states));
        $text = <<<TLA
            ---- MODULE {$name} ----
            {$extends}

            _expression ==
                LET E == INSTANCE {$root}_TEExpression IN E!expression

            _trace ==
                LET T == INSTANCE {$root}_TETrace IN T!trace

            {$property}

            _init ==
            {$each('    /\ @ = _TETrace[1].@')}

            _next ==
                \\E i, j \\in DOMAIN _TETrace:
            {$steps}{$each("        /\\ @  = _TETrace[i].@\n        /\\ @' = _TETrace[j].@")}

            {$view}====

            What each state of the trace shows. Change it, or add to it: `_TEPosition` is the
            number of the state, `_TETrace` all of the states, and `v'` the next value of v.

            ---- MODULE {$root}_TEExpression ----
            {$extends}

            expression ==
                [
                    {$each('@ |-> @', ",\n        ")}
                    \\* , position |-> _TEPosition
                    \\* , unchanged |-> {$variables[0]} = {$variables[0]}'
                ]

            ====

            ---- MODULE {$root}_TETrace ----
            {$extends}

            trace ==
                <<
            {$trace}
                >>

            ====

            TLA;
        if ($constants !== []) {
            $text .= "\n---- MODULE {$root}_TEConstants ----\nCONSTANTS " . implode(', ', $constants) . "\n\n====\n";
        }
        $lines = array_values(array_unique([
            ...array_map(self::formatConstant(...), $config->constants),
            ...array_map(static fn (int|string $model) => "    {$model} = {$model}", array_keys($models)),
            ...($isLasso ? ["    _TTraceLassoStart = {$back}", "    _TTraceLassoEnd = {$last}"] : []),
            '    _TETrace <- _trace',
        ]));
        return "{$text}\n---- CONFIG {$name} ----\nCONSTANTS\n" . implode("\n", $lines) . "\n\nINIT\n    _init\n\nNEXT\n    _next\n\n{$kind}\n    " . ($back === null ? '_inv' : '_prop')
            . "\n\nCHECK_DEADLOCK\n    FALSE\n" . ($isLasso ? "\nVIEW\n    _view\n" : '') . "\nALIAS\n    _expression\n====\n";
    }

    /**
     * @param array<ConfigValue> $values
     * @return array<string, true> the names of the model values in them
     */
    private static function modelsIn(array $values): array
    {
        $models = [];
        foreach ($values as $value) {
            $models += $value->kind === ConfigValueKind::Model ? [(string) $value->value => true] : (is_array($value->value) ? self::modelsIn($value->value) : []);
        }
        return $models;
    }

    private static function formatConstant(ConstantOverride $constant): string
    {
        $module = $constant->module === null ? '' : "[{$constant->module}]";
        return $constant->value === null
            ? "    {$constant->name} <- {$module}{$constant->replacement}"
            : "    {$constant->name} = {$module}" . self::formatValue($constant->value);
    }

    private static function formatValue(ConfigValue $value): string
    {
        return match ($value->kind) {
            ConfigValueKind::Int, ConfigValueKind::Model => (string) $value->value,
            ConfigValueKind::String => '"' . addcslashes((string) $value->value, "\"\\\n\t") . '"',
            ConfigValueKind::Bool => $value->value === true ? 'TRUE' : 'FALSE',
            ConfigValueKind::Set => '{' . implode(', ', array_map(self::formatValue(...), (array) $value->value)) . '}',
            ConfigValueKind::Tuple => '<<' . implode(', ', array_map(self::formatValue(...), (array) $value->value)) . '>>',
        };
    }
}
