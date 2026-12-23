<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\FunctionDef;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Tla;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\IntValue;

/** The specification that a class says it refines, and what its objects are in the terms of that specification. */
final readonly class Refinement
{
    /**
     * @param list<string> $variables of the specification
     * @param array<string, string> $constants the text of their values in the configuration
     */
    private function __construct(
        public FunctionDef $method,
        public string $module,
        public string $directory,
        public string $specification,
        public array $variables,
        public array $constants,
    ) {
    }

    /** @param array<int|string, mixed> $arguments of the attribute */
    public static function read(FunctionDef $method, array $arguments): self
    {
        $fail = static fn (string $reason) => new PhpSourceError("#[Refines] on {$method->getLabel()}: {$reason}", $method->file, $method->getLine());
        $path = $arguments['module'] ?? $arguments[0] ?? null;
        if (!is_string($path) || !str_ends_with($path, '.tla')) {
            throw $fail('it needs the path of a .tla file');
        }
        $file = str_starts_with($path, '/') ? $path : dirname($method->file) . "/{$path}";
        if (!is_file($file) || !is_readable($file)) {
            throw $fail("there is no file {$file}");
        }
        $source = (string) file_get_contents($file);
        try {
            $module = Parser::parseModule($source, $file);
            $variables = (new Model($module, null, [dirname($file)]))->getVariables();
            $configuration = (string) preg_replace('/\.tla$/', '.cfg', $file);
            $text = is_file($configuration) ? (string) file_get_contents($configuration) : '';
            $config = $text === '' ? null : ConfigParser::parse($text, $configuration);
        } catch (TlaError $error) {
            throw $fail($error->getMessage());
        }
        foreach ($config->constants ?? [] as $constant) {
            if ($constant->replacement !== null || $constant->module !== null) {
                throw $fail("{$configuration} replaces {$constant->name} by a definition, and here only values can be given, as in `{$constant->name} = 3`");
            }
        }
        $specification = $arguments['specification'] ?? $arguments[1] ?? $config?->specification ?? 'Spec';
        if (!is_string($specification) || preg_match('/^\w+$/', $specification) !== 1) {
            throw $fail('the second argument is the name of a formula, such as Spec');
        }
        return new self($method, $module->name, dirname($file), $specification, $variables, self::readConstants($text));
    }

    /** @return array<string, string> the assignments of a configuration, as they were written */
    private static function readConstants(string $text): array
    {
        $text = (string) preg_replace(['/\(\*.*?\*\)/s', '/\\\\\*[^\n]*/'], ' ', $text);
        $constants = [];
        $sections = preg_split('/\b(CONSTANTS?|INIT|NEXT|SPECIFICATION|INVARIANTS?|PROPERT(?:Y|IES)|(?:ACTION_)?CONSTRAINTS?|SYMMETRY|VIEW|ALIAS|POSTCONDITION|CHECK_DEADLOCK)\b/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; isset($sections[$i + 1]); $i += 2) {
            if (str_starts_with($sections[$i], 'CONSTANT')) {
                preg_match_all('/(\w+)\s*=\s*(.*?)(?=\s+\w+\s*=|\s*$)/s', $sections[$i + 1], $found, PREG_SET_ORDER);
                foreach ($found as [, $name, $value]) {
                    $constants[$name] = trim((string) preg_replace('/\s+/', ' ', $value));
                }
            }
        }
        return $constants;
    }

    /**
     * What the method answered, as TLA+ text for each variable.
     *
     * @return array<string, string>
     */
    public function translate(mixed $answer, Interpreter $interpreter): array
    {
        $names = implode(', ', $this->variables);
        if (!is_array($answer)) {
            throw $this->fail("it must return an array with the variables of {$this->module}: {$names}");
        }
        $missing = array_diff($this->variables, array_keys($answer));
        $unknown = array_diff(array_keys($answer), $this->variables);
        if ($missing !== [] || $unknown !== []) {
            throw $this->fail(($missing !== [] ? 'the array lacks ' . implode(', ', $missing) : 'the array has ' . implode(', ', $unknown) . ", which is no variable of {$this->module}") . ". Its variables are {$names}");
        }
        return array_map(fn (mixed $value) => $this->write($value, $interpreter), $answer);
    }

    private function write(mixed $value, Interpreter $interpreter): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return Tla::tuple(array_map(fn (mixed $item) => $this->write($item, $interpreter), $value));
            }
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = '(' . $this->write($key, $interpreter) . ' :> ' . $this->write($item, $interpreter) . ')';
            }
            return '(' . implode(' @@ ', $items) . ')';
        }
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) && $value >= IntValue::MIN && $value <= IntValue::MAX => $value < 0 ? "({$value})" : (string) $value,
            is_string($value) => Tla::string($value),
            $value instanceof Obj && $interpreter->classOf($value)->isEnum() => Tla::string((string) $value->props['name']),
            default => throw $this->fail('TLA+ has no value for ' . Memory::show($value, $interpreter) . '. Use integers of 32 bits, booleans, strings, null, enums and arrays of them'),
        };
    }

    private function fail(string $reason): PhpSourceError
    {
        return new PhpSourceError("{$this->method->getLabel()} has #[Refines], and {$reason}", $this->method->file, $this->method->getLine());
    }
}
