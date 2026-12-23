<?php

declare(strict_types=1);

/*
 * Runs random expressions with BcMath\Number in PHP itself and in the interpreter, and compares all that they print:
 * the value, the scale, the type, exceptions and warnings.
 *
 *   php scripts/compare-numbers.php [--count=5000] [--seed=1] [--show=20]
 *
 * It needs PHP 8.4, and compares with the PHP that runs it: use a container for each version. The interpreter runs each
 * expression twice, as in a whole program and as in a scenario. Half of the files declare strict_types. The same seed makes
 * the same expressions. Expressions that the interpreter refuses are counted, and are not differences.
 *
 * Exits with 1 when an answer differs.
 */

use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Halt;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Program;

require dirname(__DIR__) . '/vendor/autoload.php';

if (!class_exists(\BcMath\Number::class)) {
    fwrite(STDERR, "This needs PHP 8.4 with bcmath\n");
    exit(64);
}
$options = ['count' => 5000, 'seed' => 1, 'show' => 20];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(count|seed|show)=(\d+)$/', $argument, $match) !== 1) {
        fwrite(STDERR, "Usage: php scripts/compare-numbers.php [--count=5000] [--seed=1] [--show=20]\n");
        exit(64);
    }
    $options[$match[1]] = (int) $match[2];
}

final readonly class NumberExpressions
{
    private const array TEXTS = ['0', '1', '-1', '3', '7', '10', '100', '0.1', '0.10', '1.0', '1.00', '-0.00', '-0.001', '-7.25', '2.5', '-2.5', '1.005', '19.99', '0.333333', '123456789012345678901234567890.123456789', '9223372036854775808', '-9999999999.9999999999', '+5.50', '.5', '5.', '007.0700'];
    private const array WRONG = ['', 'abc', '1e3', ' 1', '1 ', '1x', '-', '0x1A', "1\0", '1,5'];
    private const array OTHERS = ['1.5', '2.0', '-0.0', '1e30', 'NAN', 'null', 'true', 'false', '[]', '[1]', 'new stdClass()', 'new Shown("2.50")', 'new Shown("no")', 'fn () => 1', 'Kind::One'];
    private const array SCALES = ['null', '0', '1', '2', '5', '20', '-1', '2147483648', '1.5', '"2"', '"x"'];
    private const array ROUNDINGS = ['HalfAwayFromZero', 'HalfTowardsZero', 'HalfEven', 'HalfOdd', 'TowardsZero', 'AwayFromZero', 'NegativeInfinity', 'PositiveInfinity'];

    public function __construct(private \Random\Randomizer $random)
    {
    }

    private function pick(array $items): string
    {
        return (string) $items[$this->random->getInt(0, count($items) - 1)];
    }

    private function happens(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    private function text(): string
    {
        if ($this->happens(3)) {
            return var_export($this->pick(self::WRONG), true);
        }
        if ($this->happens(50)) {
            return "'" . $this->pick(self::TEXTS) . "'";
        }
        $digits = fn (int $most) => implode('', array_map(fn () => (string) $this->random->getInt(0, 9), range(1, $this->random->getInt(1, $most))));
        return "'" . ($this->happens(30) ? '-' : '') . $digits($this->happens(10) ? 40 : 6) . ($this->happens(75) ? '.' . $digits($this->happens(10) ? 30 : 4) : '') . "'";
    }

    private function int(): string
    {
        return $this->pick(['0', '1', '-1', '2', '3', '-7', '10', '1000', 'PHP_INT_MAX', 'PHP_INT_MIN', (string) $this->random->getInt(-100000, 100000)]);
    }

    private function number(int $depth = 1): string
    {
        return match (true) {
            $depth > 0 && $this->happens(20) => "({$this->number($depth - 1)} {$this->pick(['+', '-', '*'])} {$this->operand($depth - 1)})",
            $depth > 0 && $this->happens(10) => "{$this->number($depth - 1)}->" . str_replace('(...)', '()', $this->method($depth - 1)),
            $this->happens(15) => "new Number({$this->int()})",
            default => "new Number({$this->text()})",
        };
    }

    /** What an operator or a method may be given, which is now and then nothing that it takes. */
    private function operand(int $depth = 1): string
    {
        return match (true) {
            $this->happens(6) => $this->pick(self::OTHERS),
            $this->happens(30) => $this->int(),
            $this->happens(30) => $this->text(),
            default => $this->number($depth),
        };
    }

    private function scale(string $before = ', '): string
    {
        return match (true) {
            $this->happens(50) => '',
            $this->happens(75) => $before . $this->pick(['0', '1', '2', '3', '10']),
            $this->happens(30) => $before . 'scale: ' . $this->pick(self::SCALES),
            default => $before . $this->pick(self::SCALES),
        };
    }

    private function method(int $depth = 0): string
    {
        $small = $this->pick(['0', '1', '2', '3', '5', '-1', '-2', "'3'", "'2.0'", "'0.5'", 'new Number(4)']);
        return match ($this->random->getInt(0, 12)) {
            0, 1 => $this->pick(['add', 'sub', 'mul', 'div', 'mod']) . "({$this->operand($depth)}{$this->scale()})",
            2 => 'div(' . $this->operand($depth) . $this->scale() . ')',
            3 => "pow({$small}{$this->scale()})",
            4 => 'sqrt(' . $this->scale('') . ')',
            5 => $this->pick(['floor', 'ceil']) . '()',
            6, 7 => 'round(' . $this->pick(['', '0', '1', '2', '-1', '-3', '12', '1.0', "'1'"]) . ')',
            8 => 'round(' . $this->pick(['0', '1', '2', '-1']) . ', ' . $this->pick(['', '\\']) . 'RoundingMode::' . $this->pick(self::ROUNDINGS) . ')',
            9 => 'mod(num: ' . $this->operand($depth) . ')',
            10 => $this->pick(['add', 'mul']) . "({$this->operand($depth)})->" . $this->pick(['value', 'scale', '__toString()', 'sqrt()']),
            11 => "powmod({$small}, " . $this->pick(['3', "'7'", '0', '1', '-5', "'2.5'", 'new Number(1000)']) . $this->scale() . ')',
            default => $this->pick(['floor(1)', 'add()', 'add(num: 1, scale: 2)', 'add(scale: 1)', 'nothing()', 'round(mode: RoundingMode::HalfEven)', 'compare(1, 2)', 'add(1, 2, 3)', 'add(number: 1)', 'mul(...[2, 3])', '__serialize()', '__clone()', 'add(...)']),
        };
    }

    /** The body of a function that gives a value. */
    public function make(): string
    {
        [$a, $b] = [$this->number(), $this->operand()];
        [$left, $right] = $this->happens(70) ? [$a, $b] : [$b, $a];
        $arithmetic = ['+', '-', '*', '/', '%', '**'];
        $exponent = $this->pick(['0', '1', '2', '3', '-1', '-2', "'2'", "'1.5'", 'new Number(3)', 'null', '[]', '1.5']);
        return match ($this->random->getInt(0, 24)) {
            0, 1, 2 => "return {$left} {$this->pick(['+', '-', '*', '/', '%'])} {$right};",
            3 => "return {$a} ** {$exponent};",
            4, 5, 6 => "return {$left} {$this->pick(['==', '!=', '<', '<=', '>', '>=', '<=>', '===', '!=='])} {$right};",
            7, 8, 9, 10 => "return ({$a})->{$this->method(1)};",
            11 => "return ({$a})->" . $this->pick(['divmod', 'compare', 'compare']) . "({$b}" . ($this->happens(20) ? $this->scale() : '') . ');',
            12 => "\$n = {$a}; " . $this->pick(['$n++; return $n;', '$n--; return $n;', 'return [$n++, $n];', 'return [--$n, $n];', "\$m = \$n; \$n {$this->pick($arithmetic)}= {$this->pick(['2', "'0.5'", $b])}; return [\$m, \$n];", '$l = [$n]; $l[0] += 1; $l[0]++; return $l;', '$o = new Holder($n); $o->number++; $o->number *= 2; return $o;']),
            13 => "return {$this->pick(['-', '+', '~', '!', '@'])}({$a});",
            14 => "return ({$this->pick(['int', 'float', 'string', 'bool', 'array', 'object'])}) ({$a});",
            // NAN is a constant to PHP, which complains about its text before the program begins.
            15 => 'return ' . str_replace('NAN', '1e31', $left) . " {$this->pick(['.', '&', '|', '^', '<<', '>>', '&&', 'xor', '??', '?:'])} " . str_replace('NAN', '1e31', $right) . ';',
            16 => "return {$this->pick(['var_dump', 'json_encode', 'json_encode', 'var_export', 'var_export', 'print_r', 'serialize', 'serialize', 'print_r', 'get_object_vars', 'gettype', 'get_debug_type', 'is_numeric', 'is_scalar', 'is_callable', 'is_iterable', 'strval', 'intval', 'floatval', 'boolval', 'strlen', 'abs', 'round', 'floor', 'sqrt', 'number_format', 'array_sum', 'count', 'get_mangled_object_vars', 'is_int', 'str_split', 'trim', 'bcsqrt', 'ctype_digit', 'array_keys', 'method_exists'])}(" . ($this->happens(60) ? $a : $this->number(0) . $this->pick([', true', ', 2'])) . ');',
            17 => "return unserialize(serialize({$a}));",
            18 => "\$n = {$a}; \$m = clone \$n; return [\$m, \$n == \$m, \$n === \$m, \$m->value, \$m->scale];",
            19 => "\$n = {$this->number(0)}; " . $this->pick(['$n->value = "1"; return $n;', '$n->scale++; return $n;', 'unset($n->value); return $n;', '$n->other = 1; return $n;', 'return $n->other;', 'return [isset($n->value), isset($n->scale), empty($n->value), empty($n->scale), isset($n->other)];', '$r = &$n->value; return $r;', 'foreach ($n as $k => $v) { echo "{$k}={$v} "; } return $n;', 'return $n[0];', 'return $n();', '$k = "sca" . "le"; return $n->$k;', 'return "{$n} {$n->value}";', '["value" => $v] = (array) $n; return $v;', 'return $n?->scale;', 'unset($n->other); return $n;', 'return $n->value[0];', '$n->value[0] = "9"; return $n;', 'return property_exists($n, "value");', '$n->__construct(5); return $n;', '$n->__unserialize(["value" => "5"]); return $n;']),
            20 => "\$list = [{$a}, {$this->number()}, {$this->int()}, {$this->text()}, {$this->number()}]; " . $this->pick(['sort($list); return $list;', 'rsort($list); return $list;', 'usort($list, fn ($x, $y) => $x <=> $y); return $list;', 'return max($list);', 'return [max(...$list), min(...$list)];', 'return min($list);', 'return array_sum($list);', 'return array_product($list);', "return in_array({$b}, \$list);", "return array_search({$b}, \$list, true);", 'return array_unique($list);', 'return implode(";", $list);', 'return array_map(fn (Number|int|string $x) => $x . "!", $list);', 'return json_encode($list);', 'return array_unique($list, SORT_REGULAR);', 'return array_reduce($list, fn ($sum, $x) => $sum + $x, new Number(0));', 'return var_export($list, true);', 'return $list == [$list[0], ...array_slice($list, 1)];', "return [[\$list[0]], {$b}] == [[(string) \$list[0]], {$this->operand()}];", "return [\$list[0], {$b}] <=> [\$list[0]->add(0, 40), {$this->number()}];", "return in_array([{$b}], [[{$b}]]);", 'return array_flip($list);', '$k = [$list[0] => 1]; return $k;', 'asort($list); return $list;']),
            21 => "return match (true) { {$a} == {$b} => 'equal', {$a} < {$b} => 'less', default => 'other' };",
            22 => "switch ({$a}) { case {$this->int()}: return 'int'; case {$b}: return 'same'; default: return 'none'; }",
            23 => $this->pick(["return typed({$b});", "return holds({$b});", "return texts({$a});", "return ints({$a});", "return left();", "return new Holder({$a}) == new Holder({$b});", "return new Holder({$a}) <=> new Holder({$a});", "return [[{$a}], 1] == [[{$a}], 1];", "return bcadd({$a}, {$this->text()}, 3);", "return pow({$a}, {$exponent});", "return [min({$a}, {$b}), max({$a}, {$b})];", "return sprintf('%s %d %.2f', {$a}, {$a}, {$a});", "return new Number(...[{$b}]);", 'return new Number();', 'return new Number(1, 2);', 'return new Number(num: "4.0");', "return ({$a}) instanceof Stringable;", "\$v = {$a}; settype(\$v, '{$this->pick(['int', 'string', 'bool', 'array', 'float'])}'); return \$v;", "return max({$a}, {$b});", "return intdiv({$a}, 2);", "return str_repeat('a', {$a});", 'return Number::class;', 'return (new ReflectionClass(Number::class))->newInstanceWithoutConstructor();', "return call_user_func([{$a}, 'add'], {$b});", "return array_map(({$a})->mul(...), [1, '2.50', {$b}]);"]),
            default => "return new Number({$b});",
        };
    }
}

/** What each function of a file prints, by its number. */
function split_output(string $text): array
{
    $parts = preg_split('/^#(\d+)\n/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $found = [];
    for ($i = 1; $i < count($parts); $i += 2) {
        // Numbers of objects say nothing about a number.
        $found[(int) $parts[$i]] = preg_replace(['/(?<=\))#\d+(?= \()/', '~ in /\S+\.php~'], ['#N', ''], $parts[$i + 1]);
    }
    return $found;
}

function write_program(array $bodies, bool $isStrict): string
{
    $functions = $calls = '';
    foreach ($bodies as $index => $body) {
        $functions .= "function f{$index}() { {$body} }\n";
        $calls .= "tell({$index});\n";
    }
    $strict = $isStrict ? 'declare(strict_types=1);' : '';
    return <<<PHP
        <?php {$strict}
        use BcMath\Number;
        enum Kind { case One; }
        class Shown implements Stringable { public function __construct(private string \$text) {} public function __toString(): string { return \$this->text; } }
        class Holder { public function __construct(public mixed \$number) {} }
        function typed(Number \$n) { return \$n->add(1); }
        function holds(Number|string|int \$n) { return \$n; }
        function texts(string \$n) { return \$n; }
        function ints(int \$n) { return \$n; }
        function left(Number \$n = new Number('0.50')) { return \$n; }
        {$functions}
        function show(mixed \$value, string \$space = ''): void
        {
            if (\$value instanceof Number) {
                echo \$space, 'Number ', \$value->value, ' scale ', \$value->scale, "\\n";
            } elseif (is_array(\$value) || (is_object(\$value) && !\$value instanceof Closure && !\$value instanceof Kind)) {
                echo \$space, is_array(\$value) ? 'array' : get_class(\$value), "\\n";
                foreach (is_array(\$value) ? \$value : get_object_vars(\$value) as \$key => \$one) {
                    echo \$space, var_export(\$key, true), " =>\\n";
                    show(\$one, "  {\$space}");
                }
            } else {
                echo \$space, get_debug_type(\$value), ' ', is_object(\$value) ? '' : var_export(\$value, true), "\\n";
            }
        }
        function tell(int \$index): void
        {
            echo "\\n#{\$index}\\n";
            try {
                show(('f' . \$index)());
            } catch (Throwable \$error) {
                for (; \$error !== null; \$error = \$error->getPrevious()) {
                    echo get_class(\$error), ' ', \$error->getCode(), ': ', \$error->getMessage(), ' line ', \$error->getLine(), "\\n";
                }
            }
        }
        function main(): void
        {
        {$calls}
        }
        if (isset(\$argv[1])) { main(); }

        PHP;
}

/** @return array{string, ?string} what the whole program printed, and why it stopped */
function interpret(string $file, string $source): array
{
    $interpreter = new Interpreter(new Program($file, source: str_replace('if (isset($argv[1]))', 'if (true)', $source)), new Plain());
    $interpreter->isCommandLine = true;
    try {
        $interpreter->runMain($file);
    } catch (PhpSourceError|Halt $error) {
        return [$interpreter->output, $error->getMessage()];
    }
    return [$interpreter->output, null];
}

/** @return array{string, ?string} the same for one of its functions, called as a scenario does */
function interpret_one(Program $program, Interpreter $interpreter, int $index): array
{
    $interpreter->output = '';
    $interpreter->reset();
    try {
        $interpreter->guard(static fn () => $interpreter->call($program->findFunction('tell') ?? throw new LogicException(), [$index]));
    } catch (PhpSourceError|Halt $error) {
        return [$interpreter->output, $error->getMessage()];
    }
    return [$interpreter->output, null];
}

$expressions = new NumberExpressions(new \Random\Randomizer(new \Random\Engine\Mt19937($options['seed'])));
$directory = sys_get_temp_dir() . '/tla-php-numbers-' . bin2hex(random_bytes(6));
mkdir($directory);
[$done, $threw, $wrong, $refused] = [0, 0, ['program' => 0, 'scenario' => 0], ['program' => [], 'scenario' => []]];
for ($part = 0; $done < $options['count']; $part++) {
    $bodies = [];
    for ($i = 0; $i < min(250, $options['count'] - $done); $i++) {
        $bodies[] = $expressions->make();
    }
    $done += count($bodies);
    $file = "{$directory}/{$part}.php";
    file_put_contents($file, $source = write_program($bodies, $part % 2 === 1));
    $php = split_output((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d opcache.enable_cli=0 -d zend.exception_ignore_args=1 -d display_errors=1 -d log_errors=0 -d html_errors=0 -d error_reporting=32767 ' . escapeshellarg($file) . ' run 2>&1'));
    if (count($php) !== count($bodies)) {
        fwrite(STDERR, 'PHP stopped at: ' . $bodies[count($php) - 1] . "\n" . end($php));
        exit(1);
    }
    $threw += count(preg_grep('/^\S+ \d+: .* line \d+$/m', $php) ?: []);
    $answers = ['program' => [], 'scenario' => []];
    for ($left = $bodies; $left !== []; ) {
        [$output, $reason] = interpret($file, preg_replace_callback('/^tell\((\d+)\);$/m', static fn (array $match) => isset($left[(int) $match[1]]) ? $match[0] : '', $source));
        $answers['program'] += split_output($output);
        $left = array_diff_key($left, $answers['program']);
        if ($reason === null) {
            break;
        }
        // It stopped at the last one that it began.
        $refused['program'][] = [$bodies[$last = array_key_last($answers['program'])], $reason];
        $answers['program'][$last] = null;
    }
    $interpreter = new Interpreter($program = new Program($file), new Plain());
    foreach ($bodies as $index => $body) {
        [$output, $reason] = interpret_one($program, $interpreter, $index);
        $answers['scenario'][$index] = split_output($output)[$index] ?? '';
        if ($reason !== null) {
            $refused['scenario'][] = [$body, $reason];
            // It stops where PHP only warns, so PHP must have said the same, but for the type that it names.
            $isTrue = preg_match('/PHP only warns here: (.*?)(?: on type string)?$/s', $reason, $match) !== 1 || str_contains($php[$index], $match[1]);
            $answers['scenario'][$index] = $isTrue ? null : $reason;
        }
    }
    foreach ($answers as $mode => $answer) {
        foreach ($bodies as $index => $body) {
            // A scenario leaves out what is deprecated, as it always does.
            // It has a short name for closures as well.
            $expected = $mode === 'program' ? $php[$index] : (string) preg_replace(['/^\nDeprecated: .*\n/m', '/\{closure:[^}]+\}/'], ['', '{closure}'], $php[$index]);
            // PHP ends the last one without the empty line that begins the next.
            if (array_key_exists($index, $answer) && ($answer[$index] === null || rtrim($answer[$index]) === rtrim($expected))) {
                continue;
            }
            if (++$wrong[$mode] <= $options['show']) {
                echo "\n{$mode}" . ($part % 2 === 1 ? ' (strict)' : '') . ": {$body}\n--- PHP\n" . trim($php[$index]) . "\n--- TLA-PHP\n" . trim($answer[$index] ?? 'nothing') . "\n";
            }
        }
    }
    unlink($file);
}
rmdir($directory);
echo "\n{$done} expressions with PHP " . PHP_VERSION . ", {$threw} of which throw\n";
foreach ($wrong as $mode => $count) {
    echo "As in a {$mode}: {$count} differ, " . count($refused[$mode]) . " were refused\n";
    $reasons = array_count_values(array_map(static fn (array $one) => (string) preg_replace('~^\S+:\d+: ~', '', $one[1]), $refused[$mode]));
    arsort($reasons);
    foreach (array_slice($reasons, 0, $options['show']) as $reason => $times) {
        echo "  {$times} x {$reason}\n";
    }
}
exit(array_sum($wrong) === 0 ? 0 : 1);
