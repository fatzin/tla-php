<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/** Writes the first version of a scenario for one method of an application: it runs, and says where the rest goes. */
final class Skeleton
{
    /** What there is a limited number of. */
    private const string LEFT = '/^(stock|on_hand|quantity|qty|seats|available|remaining|left|limit|capacity|estoque|quantidade|vagas|max_?\w+|\w+_(?:limit|capacity|left))$/i';
    /** How many of those are gone. */
    private const string GONE = '/^(taken|used|uses|sold|booked|reserved|redeemed|usos|usados|vendidos|\w+_(?:used|taken|count))$/i';
    /** Columns that hold a number, by their names. */
    private const string NUMBER = '/(^|_)(stock|balance|total|amount|quantity|qty|price|points|credits?|used|uses|seats|limit|saldo|estoque|valor|quantidade|pontos|count|cents|centavos)$/i';
    /** Until when something may be done: what is over cannot be booked, or cancelled. */
    private const string UNTIL = '/^(starts?|begins?|ends?|expires?|due|valid_?until|available_?until|closes?)(_?(at|on|date|time|until))?$/i';

    /** @var array<string, string> full names, by the short name that the text uses */
    private array $uses = [];
    /** @var array<string, array<string, string>> the rows of setUp(), by class: the code of each value */
    private array $rows = [];
    /** @var array<string, true> the classes whose row somebody refers to */
    private array $kept = [];
    /** @var list<string> what the process does before the call */
    private array $before = [];
    /** @var array<string, string> the services that the process asks for: class by variable */
    private array $services = [];
    /** @var array{string, string} the comments of the class and of the method */
    private array $docs = ['', ''];

    /** The record that the method gives back. */
    private ?string $returns = null;
    /** Whether it is a processor of API Platform. */
    private bool $isProcessor = false;
    /** @var array<string, string> the amounts that the request sends, by field: there is as much in setUp() */
    private array $amounts = [];
    /** Whether another process may have deleted what this one starts with. */
    private bool $removes = false;

    public function __construct(private readonly Sources $sources, private readonly EffectReader $reader)
    {
    }

    /** @return array{string, string} the name of the scenario, and its file */
    public function write(string $class, string $method): array
    {
        [$node] = $this->sources->findMethod($class, $method) ?? throw new \InvalidArgumentException("{$class} has no method {$method}()");
        if (Sources::isListener($node)) {
            throw new \InvalidArgumentException("Doctrine calls {$method}() when it writes an entity: write a scenario for what saves that entity, and the listener runs too");
        }
        [$this->uses, $this->rows, $this->kept, $this->services, $this->before] = [[], [], [], [], []];
        $short = self::shorten($class);
        $isPlain = in_array($method, ['__invoke', 'handle', 'execute', 'process', 'run'], true);
        $name = $short . ($isPlain ? '' : ucfirst($method)) . 'Scenario';
        foreach (['AtEnd', 'Process', 'Scenario'] as $attribute) {
            $this->use("TlaPhp\\Php\\Attribute\\{$attribute}");
        }
        foreach ($this->reader->getRecords($class, $method) as $record) {
            $this->rows[$record] ??= [];
        }
        $returns = Sources::nameOf($node->returnType);
        $this->returns = $returns !== null && $this->sources->isRecord($returns) ? $returns : null;
        $this->isProcessor = $this->sources->isA($class, '~^ApiPlatform\\\\State\\\\ProcessorInterface$~');
        $this->removes = preg_match('/delete|remove/i', $method) === 1;
        $this->docs = [(string) $this->sources->find($class)['node']->getDocComment()?->getText(), (string) $node->getDocComment()?->getText()];
        $hints = (new Hints($this->sources, $this->reader))->look($class, $method);
        [$process, $body, $times] = $this->writeProcess($class, $method, $node);
        [$binds, $fakes, $boot] = $this->writeOutside($class, $method);
        $this->writeLogin($class, $method);
        $this->rows = $this->sortRows(array_intersect_key($this->rows, $this->kept + array_slice($this->rows, 0, 8, true)));
        $options = array_unique(array_filter(array_map(static fn (array $hint) => $hint[2] === null ? null : preg_replace('/^--(\w+) (\d+)$/', '$1: $2', $hint[2]), $hints)));
        $tables = $this->rows === [] ? $this->findTables($this->reader->getSql($class, $method)) : [];
        $lines = [...["#[Scenario" . ($options === [] ? '' : '(' . implode(', ', $options) . ')') . ']'], ...$binds, "final class {$name}", '{'];
        foreach (array_keys(array_intersect_key($this->rows, $this->kept)) as $record) {
            $lines[] = "    private int|string \${$this->variable($record)};";
        }
        if ($this->rows !== []) {
            $this->use('TlaPhp\\Php\\Rows');
            array_push($lines, ...($this->kept === [] ? [] : ['']), ...['    /** The rows there are before anybody starts. A column that is not given gets a value that fits, and a relation the first row of its class. */', '    public function setUp(): void', '    {']);
            foreach ($this->rows as $record => $values) {
                $known = array_diff(array_slice($this->getColumns($record), 0, 12), array_keys($values));
                $given = implode(', ', array_map(static fn (string $column, string $code) => "'{$column}' => {$code}", array_keys($values), $values));
                $lines[] = '        ' . (isset($this->kept[$record]) ? "\$this->{$this->variable($record)} = " : '') . "Rows::add({$this->use($record)}::class" . ($given === '' ? '' : ", [{$given}]") . ');' . ($known === [] ? '' : ' // also: ' . implode(', ', $known));
            }
            $lines[] = '    }';
            $lines[] = '';
        }
        if ($tables !== []) {
            $this->use('TlaPhp\\Php\\Rows');
            array_push($lines, '    /** The tables, guessed from the SQL of the method, and the rows there are before anybody starts. */', '    public function setUp(): void', '    {');
            foreach ($tables as $table => $columns) {
                if (!$this->sources->hasMigrated((string) $table)) {
                    $lines[] = '        ' . $this->use('TlaPhp\\Php\\Model') . "::table('{$table}', [" . implode(', ', array_map(static fn (string $column, string $type) => "'{$column}' => '{$type}'", array_map(strval(...), array_keys($columns)), $columns)) . ']);';
                }
            }
            foreach ($tables as $table => $columns) {
                // One is left: that is where two at the same time matter.
                $counts = array_values(array_filter(array_keys($columns), static fn (string $column) => $columns[$column] === 'integer' && preg_match(self::NUMBER, $column) === 1));
                $known = array_diff(array_keys($columns), ['id'], $counts);
                $lines[] = "        Rows::add('{$table}'" . ($counts === [] ? '' : ', [' . implode(', ', array_map(static fn (string $column) => "'{$column}' => 1", $counts)) . ']') . ');' . ($known === [] ? '' : ' // also: ' . implode(', ', $known));
            }
            array_push($lines, '    }', '');
        }
        if ($boot !== []) {
            array_push($lines, ...['    /** Runs at the start of each process. */', '    public function boot(): void', '    {', ...array_map(static fn (string $line) => "        {$line}", $boot), '    }', '']);
        }
        $asked = implode(', ', array_map(fn (string $variable, string $type) => "{$this->use($type)} \${$variable}", array_keys($this->services), $this->services));
        array_push($lines, ...['    /** ' . ($times === 1 ? 'A worker takes the job when the queue has it.' : 'Two of these run at the same time.') . ' */', $times === 1 ? '    #[Process]' : "    #[Process(times: {$times})]", "    public function {$process}({$asked}): void", '    {']);
        foreach ([...$this->before, ...$body] as $line) {
            $lines[] = "        {$line}";
        }
        array_push($lines, '    }', '', ...$this->writeCheck($tables));
        array_push($lines, '}', ...$fakes);
        asort($this->uses);
        $imports = implode('', array_map(static fn (string $full, string $alias) => 'use ' . $full . (self::shorten($full) === $alias ? '' : " as {$alias}") . ";\n", $this->uses, array_keys($this->uses)));
        $about = $hints === [] ? " * {$short}::{$method}()" : " * {$short}::{$method}()\n" . implode("\n", array_map(static fn (array $hint) => " * - {$hint[1]}", $hints));
        return [$name, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Scenarios;\n\n{$imports}\n/**\n{$about}\n */\n" . implode("\n", $lines) . "\n"];
    }

    /** @var array<string, array<string, array<string, mixed>>> the columns of the tables that the application has, by table */
    private array $tables = [];
    /** @var array<string, list<string>> the values of the rows of setUp() that are of a table, by table: the code of each */
    private array $plainRows = [];

    /**
     * A scenario that sends a request twice at the same time.
     *
     * @param array<string, mixed> $route as Routes::weigh() gives it
     * @param array<string, array<string, array<string, mixed>>> $tables
     * @param string|null $schema a file with the tables, when the application does not say them itself
     * @return array{string, string, string} its name, its file, and one that sends the request once and notes what it answers
     */
    public function writeRoute(array $route, array $tables, ?string $schema, bool $isLoggedIn, bool $hasServers = false, bool $isAdmin = false, bool $isEmpty = false): array
    {
        [$this->uses, $this->rows, $this->kept, $this->services, $this->before, $this->plainRows, $this->amounts, $this->tables] = [[], [], [], [], [], [], [], $tables];
        [$class, $method] = [$route['class'], $route['function']];
        $words = array_filter(explode('/', (string) preg_replace('/^.*\?r=|\{[^}]*\}|\?.*$|\.php/', '', $route['path'])), static fn (string $word) => $word !== '');
        $verb = $route['method'] === 'ANY' ? 'POST' : $route['method'];
        $name = ucfirst(strtolower($verb)) . str_replace(' ', '', ucwords(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', implode(' ', $words) === '' ? 'Home' : implode(' ', $words))))) . 'Scenario';
        foreach (['AtEnd', 'Process', 'Scenario'] as $attribute) {
            $this->use("TlaPhp\\Php\\Attribute\\{$attribute}");
        }
        $app = $this->use('TlaPhp\\Php\\App');
        foreach ($class === null ? [] : $this->reader->getRecords($class, $method) as $record) {
            $this->rows[$record] ??= [];
        }
        $request = new RequestReader($this->sources, $this->reader, $class, $method);
        $node = $class === null ? null : $this->sources->findMethod($class, $method)[0] ?? null;
        $path = $this->fillPath($route['path'], $node, $request, array_values($words));
        $fields = in_array($verb, ['GET', 'DELETE'], true) ? [] : $request->getFields($route['about']);
        preg_match_all('/\{(\w+)/', $route['path'], $inPath);
        $fields = array_diff_key($fields, array_flip($inPath[1]));
        if ($fields === [] && $verb !== 'GET' && $request->takesAll() && ($table = array_key_first($this->plainRows)) !== null) {
            foreach ($this->tables[$table] as $column => $about) {
                if ($column !== 'id' && ($about['nullable'] ?? false) === false && preg_match('/_at$/', $column) !== 1) {
                    $fields[$column] = (string) $about['type'];
                }
            }
        }
        $given = [];
        foreach ($fields as $field => $rules) {
            $expected = $request->getExpected((string) $field);
            // `data.reference` is in an array of its own.
            $at = &$given;
            foreach (explode('.', (string) $field) as $part) {
                $at = is_array($at) ? $at : [];
                $at = &$at[$part];
            }
            $at = is_array($at) ? $at : ($expected === null ? $this->fillField((string) preg_replace('/^.*\./', '', (string) $field), $rules) : var_export($expected, true));
            unset($at);
        }
        $given = self::printFields($given);
        [$header, $signature] = $request->getSignature() ?? [null, null];
        $as = $isLoggedIn ? $this->writeUser($request) : null;
        $hints = $class === null ? [] : (new Hints($this->sources, $this->reader))->look($class, $method);
        $options = array_unique(array_filter(array_map(static fn (array $hint) => $hint[2] === null ? null : preg_replace('/^--(\w+) (\d+)$/', '$1: $2', $hint[2]), $hints)));
        $sent = strtolower($verb);
        $call = "\$app" . ($as === null ? '' : "->as({$as})") . ($signature === null ? '' : "->with(['{$header}' => {$signature}])") . (in_array($sent, ['get', 'post', 'put', 'patch', 'delete'], true) ? "->{$sent}(" : "->request('{$verb}', ") . $path . ($given === '' && $signature === null ? '' : ($signature === null ? ", {$given}" : ', $body')) . ')';
        $signed = $signature === null ? '' : '        $body = ' . ($given === '' ? '[]' : $given) . ";\n";
        // The user is needed by name only, in Symfony.
        $user = $as === null ? null : $this->findUser();
        $this->rows = $this->sortRows(array_intersect_key($this->rows, $this->kept + ($user === null ? [] : [$user => true]) + array_slice($this->rows, 0, 8, true)));
        // The user, whom a registration makes, is there for the login.
        $made = array_filter(array_keys($this->rows), static function (string $record) use ($user, $request): bool {
            $short = preg_quote(self::shorten($record), '/');
            return $record !== $user && preg_match("/\\b{$short}::(query\\(\\)->)?(create|firstOrCreate|insert)|\\bnew [\\w\\\\]*(?<!\\w){$short}\\b|->{$short}(s|es)\\(\\)->(create|save)/i", $request->text) === 1;
        });
        if ($isEmpty) {
            // What the request makes is perhaps there already, and may be there once.
            $this->rows = array_filter($this->rows, fn (string $record) => isset($this->kept[$record]) || !in_array($record, $made, true), ARRAY_FILTER_USE_KEY);
        }
        $this->linkRows();
        if ($isAdmin && $user !== null) {
            $this->promote($user, $request->text . ($route['about']['security'] ?? '') . $this->readClassAttributes($class));
        }
        foreach (array_keys($this->rows) as $record) {
            $columns = $this->getColumns($record);
            // creditLimit of an entity is what credit_limit is in a table.
            $columns = array_combine($columns, array_map(static fn (string $column) => strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $column)), $columns));
            foreach (preg_grep(self::LEFT, $columns) ?: [] as $column => $_) {
                $this->rows[$record] += [$column => '1'];
            }
            // Of an amount that is 0, and of a day that is over, no order takes anything away.
            foreach ($columns as $column => $plain) {
                if (preg_match(self::NUMBER, $plain) === 1 && preg_match(self::GONE, $plain) !== 1) {
                    $this->rows[$record] += [$column => $this->amounts[$column] ?? '10'];
                } elseif (preg_match(self::UNTIL, $plain) === 1) {
                    $this->rows[$record] += [$column => $this->sources->isEntity($record) ? "new \\DateTimeImmutable('2026-02-01')" : "'2026-02-01 00:00:00'"];
                }
            }
        }
        $setUp = $schema === null ? [] : ['        ' . $this->use('TlaPhp\\Php\\Model') . "::schema('{$schema}');"];
        foreach ($this->rows as $record => $values) {
            $known = array_diff(array_slice($this->getColumns($record), 0, 12), array_keys($values));
            $setUp[] = '        ' . (isset($this->kept[$record]) ? "\$this->{$this->variable($record)} = " : '') . "{$this->use('TlaPhp\\Php\\Rows')}::add({$this->use($record)}::class" . self::printRow($values) . ');' . ($known === [] ? '' : ' // also: ' . implode(', ', $known));
        }
        foreach ($this->plainRows as $table => $values) {
            $known = array_diff(array_slice(array_keys($this->tables[$table]), 0, 14), ['id'], array_keys($values));
            $setUp[] = '        ' . (isset($this->kept[$table]) ? "\$this->{$this->variable($table)} = " : '') . "{$this->use('TlaPhp\\Php\\Rows')}::add('{$table}'" . self::printRow($values) . ');' . ($known === [] ? '' : ' // also: ' . implode(', ', $known));
        }
        $build = function (bool $isProbe) use ($route, $name, $app, $signed, $call, $setUp, $options, $hints, $class, $method, $verb, $hasServers, $made): string {
            $lines = ['#[Scenario' . ($options === [] || $isProbe ? '' : '(' . implode(', ', $options) . ')') . ']', "final class {$name}", '{'];
            foreach (array_keys($this->kept) as $record) {
                $lines[] = "    private int|string \${$this->variable((string) $record)};";
            }
            if ($setUp !== []) {
                array_push($lines, ...($this->kept === [] ? [] : ['']), ...['    /** What there is before anybody asks. A column that is not given gets a value that fits. */', '    public function setUp(): void', '    {', ...$setUp, '    }', '']);
            }
            if ($hasServers) {
                array_push($lines, '    /** What other servers answer. Look at the address to answer each as it does, or at a number to have one fail. */', "    public function boot({$app} \$app): void", '    {', "        \$app->http(static fn (string \$method, string \$url): array => ['ok' => true, 'id' => 1, 'status' => 'ok']);", '    }', '');
            }
            if ($isProbe) {
                $model = '\\TlaPhp\\Php\\Model';
                array_push($lines, '    #[Process]', "    public function {$this->nameVerb($verb)}({$app} \$app): void", '    {', "        \$rows = static function (): array { \$all = []; foreach (\\TlaPhp\\op('tables') as \$table) { \$all[\$table] = json_encode({$model}::rows(\$table), JSON_INVALID_UTF8_SUBSTITUTE); } return \$all; };", "        \$before = \$rows();", "{$signed}        \$answer = {$call};", "        \$after = \$rows();", "        {$model}::record('answer', [\$answer->status, substr(\$answer->body, 0, 4000), \$answer->header('location'), array_keys(array_filter(\$after, static fn (\$text, \$table) => \$text !== (\$before[\$table] ?? null), ARRAY_FILTER_USE_BOTH))]);", '    }', '', '    #[\\TlaPhp\\Php\\Attribute\\AtEnd]', '    public function tell(): bool', '    {', "        \\TlaPhp\\note('answer: ' . json_encode({$model}::recorded('answer'), JSON_INVALID_UTF8_SUBSTITUTE));", '        return true;', '    }', '}');
            } else {
                $example = $this->writeExample(array_values($made)[0] ?? null);
                array_push(
                    $lines,
                    '    /** Two of these run at the same time. */',
                    '    #[Process(times: 2)]',
                    "    public function {$this->nameVerb($verb)}({$app} \$app): void",
                    '    {',
                    "{$signed}        {$call};",
                    '    }',
                    '',
                    '    // Without a rule here, what is checked is that every order ends as if one request came after the other.',
                    '    // A rule of your own is checked too, and says more:',
                    '    //',
                    '    // #[AtEnd]',
                    '    // public function holds(): bool',
                    '    // {',
                    "    //     return {$example};",
                    '    // }',
                    '}',
                );
            }
            $uses = $this->uses;
            asort($uses);
            $imports = implode('', array_map(static fn (string $full, string $alias) => 'use ' . $full . (self::shorten($full) === $alias ? '' : " as {$alias}") . ";\n", $uses, array_keys($uses)));
            $about = [" * {$route['method']} {$route['path']}" . ($class === null ? '' : ': ' . (str_ends_with($class, '.php') ? $class : self::shorten($class) . "::{$method}()")), ...array_map(static fn (array $hint) => " * - {$hint[1]}", array_values($hints))];
            return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Scenarios;\n\n{$imports}\n/**\n" . implode("\n", $about) . "\n */\n" . implode("\n", $lines) . "\n";
        };
        return [$name, $build(false), $build(true)];
    }

    /** @param array<string, mixed> $fields the code of each, or an array of more */
    private static function printFields(array $fields): string
    {
        return $fields === [] ? '' : '[' . implode(', ', array_map(static fn (string $name, string|array $code) => "'{$name}' => " . (is_array($code) ? self::printFields($code) : $code), array_map(strval(...), array_keys($fields)), $fields)) . ']';
    }

    /** @param array<string, string> $values */
    private static function printRow(array $values): string
    {
        return $values === [] ? '' : ', [' . implode(', ', array_map(static fn (string $column, string $code) => "'{$column}' => {$code}", array_keys($values), $values)) . ']';
    }

    private function nameVerb(string $verb): string
    {
        return 'send' . ucfirst(strtolower($verb));
    }

    /** @param list<string> $words of the path, without its variables */
    private function fillPath(string $path, ?Stmt\ClassMethod $node, RequestReader $request, array $words): string
    {
        $this->findPlainRows($words, $request);
        $before = '';
        $code = [];
        foreach (preg_split('/\{(\w+)(?::(\w+))?\??\}/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE) === false ? [] : preg_split('/(\{[^}]*\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            if (preg_match('/^\{(\w+)(?::(\w+))?\??\}$/', $part, $match) !== 1) {
                $before .= $part;
                $code[] = $part;
                continue;
            }
            $segments = array_values(array_filter(explode('/', $before)));
            $value = $this->fillVariable($match[1], $match[2] ?? null, $node, $segments === [] ? '' : $segments[count($segments) - 1]);
            $code[] = str_starts_with($value, '$') ? "{{$value}}" : $value;
        }
        $text = implode('', $code);
        return str_contains($text, '{$') ? "\"{$text}\"" : "'{$text}'";
    }

    /** The value of a variable of the path: the number of a row of setUp(), or a text that a row has. */
    private function fillVariable(string $name, ?string $column, ?Stmt\ClassMethod $node, string $segment): string
    {
        $record = null;
        $plain = static fn (string $text): string => strtolower(str_replace(['_', '-'], '', $text));
        $wanted = $plain((string) preg_replace('/(_?id|_?uuid|_?number)$/i', '', $name));
        $records = array_keys($this->rows);
        $others = [];
        foreach ($node->params ?? [] as $param) {
            $type = Sources::nameOf($param->type);
            if ($type !== null && $this->sources->isRecord($type) && $param->var instanceof Expr\Variable && !Sources::hasAttribute($param, '~\\\\CurrentUser$~')) {
                $type = $this->sources->find($type)['name'];
                if ($param->var->name === $name || $param->var->name === $wanted) {
                    $record = $type;
                } else {
                    $others[] = $type;
                }
            }
        }
        foreach ($record === null ? [...$others, ...$records] : [] as $one) {
            $short = $plain(self::shorten($one));
            if (in_array($short, array_filter([$wanted, $plain($this->singular($segment))]), true)) {
                $record = $one;
                break;
            }
        }
        // The only record that is given is the one of the path, as with `/orders/{id}/rate` and `Purchase $order`.
        $record ??= count($others) === 1 && ($name === 'id' || $name === ($column ?? '')) ? $others[0] : null;
        $isKey = $column === null && preg_match('/(^|_)(id|uuid|number)$|^\w+I[dD]$/', $name) === 1 || ($record !== null && $column === null && $plain(self::shorten($record)) === $plain($name));
        // A model of Laravel may say which column the path has.
        $key = $record === null || $column !== null ? null : $this->sources->findMethod($record, 'getRouteKeyName')[0] ?? null;
        $said = $key === null ? null : (new NodeFinder())->findFirstInstanceOf($key->stmts ?? [], Node\Scalar\String_::class);
        if ($said instanceof Node\Scalar\String_ && $said->value !== 'id') {
            [$column, $isKey] = [$said->value, false];
        }
        if ($record !== null) {
            if ($isKey) {
                return $this->refer($record);
            }
            $column ??= $name;
            $value = "{$column}-1";
            if (in_array($column, $this->getColumns($record), true)) {
                $this->rows[$record][$column] = "'{$value}'";
                return $value;
            }
            return $this->refer($record);
        }
        foreach (array_keys($this->plainRows) as $table) {
            $short = $plain($this->singular($table));
            if (!in_array($short, array_filter([$wanted, $plain($this->singular($segment))]), true)) {
                continue;
            }
            if ($isKey || !isset($this->tables[$table][$column ?? $name])) {
                $this->kept[$table] = true;
                return "\$this->{$this->variable($table)}";
            }
            $this->plainRows[$table][$column ?? $name] = "'{$name}-1'";
            return "{$name}-1";
        }
        return $isKey || preg_match('/^p\d+$|page|year|month/', $name) === 1 ? '1' : $name;
    }

    private function singular(string $word): string
    {
        return (string) preg_replace(['/ies$/i', '/(ss|x|ch|sh)es$/i', '/(?<!s)s$/i'], ['y', '$1', ''], str_replace('-', '_', $word));
    }

    /** The tables that the code and the path name, for an application whose rows are not of classes that are known. @param list<string> $words */
    private function findPlainRows(array $words, RequestReader $request): void
    {
        if ($this->rows !== []) {
            return;
        }
        $user = array_values(preg_grep('/^(users?|accounts?|customers?|members?|usuarios?|clientes?)$/i', array_keys($this->tables)) ?: [])[0] ?? null;
        foreach (array_keys($this->tables) as $table) {
            $table = (string) $table;
            $single = $this->singular($table);
            $isInPath = array_filter($words, fn (string $word) => strcasecmp($this->singular($word), $single) === 0) !== [];
            $class = str_replace(' ', '', ucwords(str_replace('_', ' ', $single)));
            $isRead = preg_match('/\b(?:FROM|JOIN|UPDATE)\s+[`"\\\\]*' . $table . '\b|[\'"]' . $table . '[\'"]|(?<!new )\b' . $class . '(?:s|Model|Table)?\b/i', $request->text) === 1;
            $isOnlyAdded = preg_match_all('/\b' . $table . '\b/i', $request->text) === preg_match_all('/(?:INSERT\s+(?:IGNORE\s+)?INTO\s+[`"\\\\]*|insert\([\'"]|(?:table|from|into)\([\'"])' . $table . '[\'"`\\\\]*(?:\)->insert)?/i', $request->text) && preg_match('/\b(FROM|JOIN|UPDATE)\s+[`"\\\\]*' . $table . '\b/i', $request->text) !== 1;
            if ($isInPath || ($isRead && !$isOnlyAdded && $table !== $user)) {
                $this->plainRows[$table] = [];
                foreach ($this->tables[$table] as $column => $about) {
                    // One is left: that is where two at the same time matter.
                    if (in_array($about['type'], ['int', 'integer'], true) && preg_match(self::LEFT, (string) $column) === 1) {
                        $this->plainRows[$table][(string) $column] = '1';
                    }
                }
            }
        }
        // What the path names comes first.
        uksort($this->plainRows, fn (string $a, string $b) => (int) $this->isNamed($b, $words) <=> (int) $this->isNamed($a, $words));
    }

    /** @param list<string> $words */
    private function isNamed(string $table, array $words): bool
    {
        return array_filter($words, fn (string $word) => strcasecmp($this->singular($word), $this->singular($table)) === 0) !== [];
    }

    private function fillField(string $name, string $rules): string
    {
        // `depot` is the number of the depot as well, unless its rules say that it is something else.
        $isPlain = preg_match('/string|array|bool|date|email|\bin:/i', $rules) !== 1;
        foreach (preg_match($isPlain ? '/^(\w+?)(?:_id|Id)?$/' : '/^(\w+?)(?:_id|Id)$/', $name, $match) === 1 ? [...array_keys($this->rows), ...array_keys($this->plainRows)] : [] as $record) {
            if (strcasecmp(str_replace('_', '', $match[1]), str_replace('_', '', isset($this->plainRows[$record]) ? $this->singular($record) : self::shorten($record))) === 0) {
                $this->rows += isset($this->plainRows[$record]) ? [] : [$record => []];
                $this->kept[$record] = true;
                return "\$this->{$this->variable((string) $record)}";
            }
        }
        // A text that a row of setUp() has, such as the code of a coupon.
        foreach (preg_match('/^(code|codigo|coupon|cupom|token|slug|sku|reference)$/i', $name) === 1 ? array_keys($this->plainRows) : [] as $table) {
            $column = isset($this->tables[$table][$name]) ? $name : 'code';
            if (isset($this->tables[$table][$column])) {
                $this->plainRows[$table][$column] = "'{$name}-1'";
                return "'{$name}-1'";
            }
        }
        foreach (preg_match('/^(code|codigo|coupon|cupom|token|slug|sku|reference)$/i', $name) === 1 ? array_keys($this->rows) : [] as $record) {
            $column = in_array($name, $this->getColumns($record), true) ? $name : 'code';
            if (in_array($column, $this->getColumns($record), true)) {
                $this->rows[$record][$column] = "'{$name}-1'";
                return "'{$name}-1'";
            }
        }
        return match (true) {
            preg_match('/\bin:([^,|\'"\]]+)/', $rules, $match) === 1 => "'{$match[1]}'",
            preg_match('/\barray\b/i', $rules) === 1 => '[1]',
            preg_match('/bool/i', $rules) === 1 || preg_match('/^(is|has|accept)[_A-Z]/', $name) === 1 => 'true',
            preg_match('/email/i', "{$name} {$rules}") === 1 => "'ana@example.com'",
            preg_match('/pass(word)?|senha/i', $name) === 1 => "'secret-1234'",
            // As much as there is of it in setUp().
            preg_match('/(^|_)(amount|valor|cents|centavos|credits|points|pontos)$/i', $name) === 1 => $this->amounts[$name] = (string) max(10, preg_match('/\bmin:(\d+)/', $rules, $match) === 1 ? (int) $match[1] : 0),
            preg_match('/\bint\b|integer|numeric|exists:|float|decimal|Positive|Digits|is_natural/i', $rules) === 1 || preg_match(self::NUMBER, $name) === 1 || preg_match('/(_id|Id)$/', $name) === 1 => '1',
            preg_match('/date/i', $rules) === 1 || preg_match('/(_at|_on|[dD]ate|[dD]ay)$/', $name) === 1 => "'2026-01-01'",
            default => "'{$name}'",
        };
    }

    /** The code of who is logged in, for App::as(). */
    private function writeUser(RequestReader $request): ?string
    {
        $user = $this->findUser();
        if ($user !== null && $this->sources->isEntity($user)) {
            // The user provider finds it by what getUserIdentifier() gives.
            $identifier = $this->sources->findMethod($user, 'getUserIdentifier')[0] ?? null;
            $fetch = $identifier === null ? null : (new NodeFinder())->findFirstInstanceOf($identifier->stmts ?? [], Expr\PropertyFetch::class);
            $property = $fetch instanceof Expr\PropertyFetch && $fetch->name instanceof Node\Identifier ? $fetch->name->toString() : 'email';
            $value = $property === 'email' ? "'ana@example.com'" : "'ana'";
            $this->rows[$user][$property] = $value;
            return $value;
        }
        if ($user !== null) {
            return $this->refer($user);
        }
        $table = array_values(preg_grep('/^(users?|accounts?|customers?|members?|usuarios?|clientes?)$/i', array_keys($this->tables)) ?: [])[0] ?? null;
        $key = $request->getSessionKey();
        if ($table === null || $key === null) {
            return null;
        }
        $this->plainRows[$table] ??= [];
        $this->kept[$table] = true;
        return "['{$key}' => \$this->{$this->variable($table)}]";
    }

    /** @param string|null $made the record that the request makes */
    private function writeExample(?string $made): string
    {
        [$table, $columns] = ['orders', []];
        $user = $this->findUser();
        foreach ($this->plainRows as $one => $values) {
            [$table, $columns] = [$one, array_keys($this->tables[$one])];
            break;
        }
        if ($columns === []) {
            $records = array_keys($this->rows);
            usort($records, static fn (string $a, string $b) => (int) ($a === $user) <=> (int) ($b === $user));
            foreach (array_slice($records, 0, 1) as $record) {
                $table = $this->nameTable($record);
                $columns = isset($this->tables[$table]) ? array_keys($this->tables[$table]) : $this->getColumns($record);
            }
        }
        // How many fit is a rule about the rows that refer to it.
        $size = array_values(preg_grep('/^(capacity|limit|max_?\w+)$/i', array_map(strval(...), $columns)) ?: [])[0] ?? null;
        foreach ($size === null || $made === null ? [] : [$this->nameTable($made) => $this->tables[$this->nameTable($made)] ?? []] as $other => $about) {
            if (isset($about[$this->singular($table) . '_id']) || isset($about[preg_replace('/^.*_/', '', $this->singular($table)) . '_id'])) {
                return "count({$this->use('TlaPhp\\Php\\Model')}::rows('{$other}')) <= {$this->use('TlaPhp\\Php\\Model')}::rows('{$table}')[0]['{$size}']";
            }
        }
        if ($made !== null) {
            return "count({$this->use('TlaPhp\\Php\\Model')}::rows('{$this->nameTable($made)}')) === 1";
        }
        $row = "{$this->use('TlaPhp\\Php\\Model')}::rows('{$table}')[0]";
        $find = static fn (string $pattern): ?string => array_values(preg_grep($pattern, array_map(strval(...), $columns)) ?: [])[0] ?? null;
        [$left, $gone, $number] = [$find(self::LEFT), $find(self::GONE), $find(self::NUMBER)];
        return match (true) {
            $left !== null && $gone !== null => "{$row}['{$gone}'] <= {$row}['{$left}']",
            $left !== null && $left !== $size => "{$row}['{$left}'] >= 0",
            $number !== null && preg_match('/price|total|amount|cents/i', $number) !== 1 => "{$row}['{$number}'] >= 0",
            // What somebody has left is more of a rule than how many shops there are.
            $user !== null && ($balance = array_values(preg_grep('/^(balance|credits?|points|saldo|pontos)$/i', $this->getColumns($user)) ?: [])[0] ?? null) !== null => "{$this->use('TlaPhp\\Php\\Model')}::rows('{$this->nameTable($user)}')[0]['{$balance}'] >= 0",
            default => "count({$this->use('TlaPhp\\Php\\Model')}::rows('{$table}')) === 1",
        };
    }

    /** The table that a record is most likely in, as the application or the usual way calls it. */
    private function nameTable(string $record): string
    {
        return $this->findTable($record) ?? strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', self::shorten($record)));
    }

    private static function shorten(string $class): string
    {
        return substr($class, ($at = strrpos($class, '\\')) === false ? 0 : $at + 1);
    }

    /**
     * The rows that others refer to come first, since the first row is what a foreign key gets.
     *
     * @param array<string, array<string, string>> $rows
     * @return array<string, array<string, string>>
     */
    private function sortRows(array $rows): array
    {
        $sorted = [];
        $add = function (string $record) use (&$add, &$sorted, &$rows): void {
            if (!isset($rows[$record])) {
                return;
            }
            $values = $rows[$record];
            unset($rows[$record]);
            foreach ($this->sources->find($record)['node']->getProperties() as $property) {
                if (Sources::hasAttribute($property, '~\\\\(ManyToOne|OneToOne)$~') && Sources::nameOf($property->type) !== null) {
                    $add(Sources::nameOf($property->type));
                }
            }
            foreach ($this->sources->isModel($record) ? $this->sources->find($record)['node']->getMethods() : [] as $method) {
                [$parent, $isParent] = $this->sources->getRelated($record, $method->name->toString()) ?? ['', false];
                if ($isParent) {
                    $add($parent);
                }
            }
            $sorted[$record] = $values;
        };
        foreach (array_keys($rows) as $record) {
            $add($record);
        }
        return $sorted;
    }

    /** A customer who logs in is nobody without the row of the customer: a relation with the name of its class is given, although it may be empty. */
    private function linkRows(): void
    {
        $before = [];
        foreach (array_keys($this->rows) as $record) {
            $node = $this->sources->find($record)['node'];
            foreach ($this->sources->isEntity($record) ? $node->getProperties() : [] as $property) {
                $type = Sources::nameOf($property->type);
                $name = $property->props[0]->name->toString();
                $isMapped = false;
                foreach ($property->attrGroups as $group) {
                    foreach ($group->attrs as $attribute) {
                        $isMapped = $isMapped || array_filter($attribute->args, static fn (Node\Arg $arg) => $arg->name?->toString() === 'mappedBy') !== [];
                    }
                }
                if ($type !== null && !$isMapped && isset($before[$type]) && !isset($this->rows[$record][$name]) && strcasecmp($name, self::shorten($type)) === 0 && Sources::hasAttribute($property, '~\\\\(ManyToOne|OneToOne)$~')) {
                    $this->rows[$record][$name] = $this->refer($type);
                }
            }
            foreach ($this->sources->isModel($record) ? $node->getMethods() : [] as $method) {
                [$parent, $isParent] = $this->sources->getRelated($record, $method->name->toString()) ?? ['', false];
                $column = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $method->name->toString())) . '_id';
                if ($isParent && isset($before[$parent]) && strcasecmp($method->name->toString(), self::shorten($parent)) === 0 && !isset($this->rows[$record][$column]) && in_array($column, $this->getColumns($record), true)) {
                    $this->rows[$record][$column] = $this->refer($parent);
                }
            }
            $before[$record] = true;
        }
    }

    /** Makes the user one who may do it, as far as a column says that. */
    private function promote(string $user, string $text): void
    {
        $columns = $this->getColumns($user);
        if (in_array('roles', $columns, true)) {
            preg_match_all('/\bROLE_\w+/', $text, $match);
            $roles = array_values(array_unique(array_diff($match[0], ['ROLE_USER']))) ?: ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];
            $this->rows[$user]['roles'] = "['" . implode("', '", $roles) . "']";
        }
        foreach ($columns as $column) {
            if (preg_match('/^(is_?)?(super_?)?(admin|staff|manager|moderator|operator|employee)$/i', $column) === 1 || (preg_match('/^(is|can)_?[a-z]/i', $column) === 1 && preg_match('/\b' . $column . '\b/', $text) === 1)) {
                $this->rows[$user][$column] = 'true';
            } elseif ($column === 'role') {
                $this->rows[$user][$column] = "'admin'";
            }
        }
    }

    private function readClassAttributes(?string $class): string
    {
        $node = $class === null ? null : $this->sources->find($class)['node'] ?? null;
        return $node instanceof Stmt\Class_ && $node->attrGroups !== [] ? (new \PhpParser\PrettyPrinter\Standard())->prettyPrint([new Stmt\Class_('X', ['attrGroups' => $node->attrGroups])]) : '';
    }

    private function use(string $class): string
    {
        $class = ltrim($class, '\\');
        $short = self::shorten($class);
        for ($i = 2; isset($this->uses[$short]) && $this->uses[$short] !== $class; $i++) {
            $short = self::shorten($class) . $i;
        }
        $this->uses[$short] = $class;
        return $short;
    }

    private function variable(string $class): string
    {
        // APIOrderController becomes $apiOrderController.
        if (isset($this->tables[$class])) {
            return lcfirst(str_replace(' ', '', ucwords(str_replace(['_', '.'], ' ', $this->singular($class)))));
        }
        return (string) preg_replace_callback('/^[A-Z]+(?=[A-Z][a-z]|\d|$)|^[A-Z]/', static fn (array $match) => strtolower($match[0]), self::shorten($class));
    }

    /** @return array{string, list<string>, int} the name of the method, its lines, and how many run */
    private function writeProcess(string $class, string $method, Stmt\ClassMethod $node): array
    {
        $isWorker = (new Hints($this->sources, $this->reader))->isWorker($class, $method);
        if ($isWorker && $method === 'handle' && $this->sources->isModel($class) === false) {
            return ['send', [$this->use($class) . '::dispatch(' . implode(', ', $this->arguments($class, '__construct')) . ');'], 1];
        }
        if ($isWorker) {
            $message = Sources::nameOf($node->params[0]->type ?? null);
            if ($message !== null) {
                $this->services['bus'] = 'Symfony\\Component\\Messenger\\MessageBusInterface';
                return ['send', ["\$bus->dispatch({$this->build($message)});"], 1];
            }
        }
        if ($this->sources->isA($class, '~^Symfony\\\\Component\\\\Console\\\\Command\\\\Command$~') && in_array($method, ['execute', '__invoke'], true)) {
            $this->services['command'] = $class;
            $input = $this->use('Symfony\\Component\\Console\\Input\\ArrayInput');
            $output = $this->use('Symfony\\Component\\Console\\Output\\NullOutput');
            return ['command', ["\$command->run(new {$input}([" . implode(', ', $this->commandArguments($class)) . "]), new {$output}());"], 2];
        }
        if ($method === 'handle' && $this->sources->isA($class, '~^Illuminate\\\\Console\\\\Command$~')) {
            $given = array_map(static fn (string $name) => "'{$name}' => '1'", $this->getRequiredArguments($class));
            return ['command', [$this->use('Illuminate\\Support\\Facades\\Artisan') . "::call({$this->use($class)}::class" . ($given === [] ? '' : ', [' . implode(', ', $given) . ']') . ');'], 2];
        }
        $object = $this->variable($class);
        $isRecord = $this->sources->isRecord($class);
        if (!$isRecord) {
            $this->services[$object] = $class;
        }
        $arguments = $this->arguments($class, $method);
        $target = $isRecord ? $this->fetch($class) : "\${$object}";
        $call = $method === '__invoke' ? "{$target}({$this->join($arguments)});" : "{$target}->{$method}({$this->join($arguments)});";
        $name = preg_match('/^(__|setUp$|boot$)/', $method) === 1 ? 'request' : $method;
        return [$name, [$call], 2];
    }

    /** @param list<string> $arguments */
    private function join(array $arguments): string
    {
        return implode(', ', $arguments);
    }

    /** @return list<string> */
    private function getRequiredArguments(string $class): array
    {
        $signature = '';
        foreach ($this->sources->find($class)['node']->getProperties() as $property) {
            if ($property->props[0]->name->toString() === 'signature' && $property->props[0]->default instanceof Node\Scalar\String_) {
                $signature = $property->props[0]->default->value;
            }
        }
        foreach ($this->sources->find($class)['node']->attrGroups as $group) {
            $value = $group->attrs[0]->args[0]->value ?? null;
            if ($group->attrs[0]->name->getLast() === 'Signature' && $value instanceof Node\Scalar\String_) {
                $signature = $value->value;
            }
        }
        preg_match_all('/\{\s*([^\s{}:=?*-][^\s{}:=?*]*)\*?\s*(?::[^}]*)?\}/', $signature, $matches);
        return $matches[1];
    }

    /** @return list<string> */
    private function commandArguments(string $class): array
    {
        $given = [];
        $configure = $this->sources->findMethod($class, 'configure')[0] ?? null;
        foreach ($configure === null ? [] : (new NodeFinder())->findInstanceOf($configure->stmts ?? [], Expr\MethodCall::class) as $call) {
            $args = $call->getArgs();
            if ($call->name instanceof Node\Identifier && $call->name->toString() === 'addArgument' && ($args[0]->value ?? null) instanceof Node\Scalar\String_ && str_contains((new Standard())->prettyPrint($args), 'REQUIRED')) {
                $given[] = "'{$args[0]->value->value}' => '1'";
            }
        }
        foreach ($this->sources->findMethod($class, '__invoke')[0]->params ?? [] as $param) {
            if (Sources::hasAttribute($param, '~\\\\Attribute\\\\Argument$~') && $param->default === null && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $given[] = '\'' . strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $param->var->name)) . "' => {$this->value($param, 1)}";
            }
        }
        return $given;
    }

    /** @return list<string> the code of a value for each parameter that needs one */
    private function arguments(string $class, string $method, int $depth = 0): array
    {
        $found = $this->sources->findMethod($class, $method);
        $given = [];
        foreach ($found === null ? [] : $found[0]->params as $param) {
            if ($param->default !== null || $param->variadic) {
                // Those after it are given by name, or not at all.
                break;
            }
            $given[] = $this->value($param, $depth);
        }
        return $given;
    }

    private function value(Node\Param $param, int $depth): string
    {
        $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : 'value';
        $type = Sources::nameOf($param->type);
        if ($type === null && ($param->type === null || ($param->type instanceof Node\Identifier && $param->type->toString() === 'mixed'))) {
            $type = $this->readDoc($name) ?? ($name === 'data' && $this->isProcessor ? $this->returns ?? array_key_first($this->rows) : null);
        }
        if ($type !== null) {
            return $this->object($type, $name, $depth);
        }
        $plain = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
        $plain = $plain instanceof Node\UnionType ? ($plain->types[0] ?? null) : $plain;
        $kind = $plain instanceof Node\Identifier ? $plain->toLowerString() : 'mixed';
        // $couponId, or $coupon, is the number of the coupon that setUp() adds.
        foreach (array_keys($this->rows) as $record) {
            $short = $this->variable($record);
            if (in_array($name, ["{$short}Id", "{$short}_id", "id{$this->use($record)}"], true) || ($name === $short && $kind !== 'array')) {
                return ($kind === 'string' ? '(string) ' : '') . $this->refer($record);
            }
        }
        // $orderId may be that of a SalesOrder, when nothing else is an order.
        $near = preg_match('/^(\w+?)(Id|_id)$/', $name, $match) !== 1 ? [] : array_filter(array_keys($this->rows), static fn (string $record) => str_ends_with(self::shorten($record), ucfirst($match[1])));
        if (count($near) === 1) {
            return ($kind === 'string' ? '(string) ' : '') . $this->refer(array_values($near)[0]);
        }
        if ($name === 'id' && $this->rows !== []) {
            return ($kind === 'string' ? '(string) ' : '') . $this->refer((string) array_key_first($this->rows));
        }
        $value = match ($kind) {
            'int' => '1',
            'float' => '1.0',
            'bool', 'true' => 'true',
            'false' => 'false',
            'array', 'iterable' => '[]',
            'callable' => 'fn () => null',
            default => "'{$name}'",
        };
        // A text such as $code is that of the row that has such a column.
        foreach ($kind === 'string' ? array_keys($this->rows) : [] as $record) {
            if (in_array($name, $this->getColumns($record), true)) {
                $this->rows[$record][$name] = $value;
                break;
            }
        }
        return $value;
    }

    /** The class that the comments of the method, or of the class for a processor of API Platform, give to a parameter. */
    private function readDoc(string $name): ?string
    {
        $type = preg_match('/@param\s+\??([\w\\\\]+)[^\n]*\$' . preg_quote($name, '/') . '\b/', $this->docs[1], $match) === 1
            || ($name === 'data' && preg_match('/@implements\s+ProcessorInterface<\s*([\w\\\\]+)/', $this->docs[0], $match) === 1) ? $match[1] : null;
        $found = $type === null ? [] : $this->sources->search($type);
        return count($found) === 1 ? $found[0] : null;
    }

    private function refer(string $record): string
    {
        $this->rows[$record] ??= [];
        $this->kept[$record] = true;
        return "\$this->{$this->variable($record)}";
    }

    /** The code that reads the row of a record. */
    private function fetch(string $record): string
    {
        $number = $this->refer($record);
        $short = $this->use($record);
        if ($this->sources->isEntity($record)) {
            $this->services = ['em' => 'Doctrine\\ORM\\EntityManagerInterface'] + $this->services;
            return "\$em->find({$short}::class, {$number})" . ($this->removes ? " ?? throw new \\DomainException('It is gone')" : '');
        }
        return $this->sources->isA($record, '~yii~i') ? "{$short}::findOne({$number})" : "{$short}::findOrFail({$number})";
    }

    private function object(string $type, string $name, int $depth): string
    {
        $found = $this->sources->find($type);
        if ($found === null && preg_match('~\\\\Request$~', $type) === 1) {
            return "{$this->use($type)}::create('/', 'POST', [])";
        }
        if ($found === null) {
            return match (true) {
                preg_match('~^(Symfony\\\\Component\\\\Uid\\\\Uuid|Ramsey\\\\Uuid\\\\Uuid)(V\d|Interface)?$~', $type, $match) === 1 => $this->use($match[1]) . "::fromString('00000000-0000-4000-8000-000000000001')",
                $type === 'Symfony\\Component\\Uid\\Ulid' => "{$this->use($type)}::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV')",
                $type === 'ApiPlatform\\Metadata\\Operation' => 'new ' . $this->use('ApiPlatform\\Metadata\\Post') . '()',
                preg_match('~^DateTime(Interface|Immutable)?$~', $type) === 1 => $type === 'DateTime' ? 'new \\DateTime()' : 'new \\DateTimeImmutable()',
                preg_match('~UserInterface$|\\\\Authenticatable$~', $type) === 1 && $this->findUser() !== null => $this->fetch((string) $this->findUser()),
                // The SDK is in vendor/, and no container makes what an event brings.
                preg_match('~^Stripe\\\\(?!StripeClient|Service|Webhook)\w+$~', $type) === 1 => "{$this->use($type)}::constructFrom(['id' => '{$name}_1'])",
                default => $this->service($type, $name),
            };
        }
        if ($this->sources->isRecord($type)) {
            return $this->fetch($found['name']);
        }
        if ($found['node'] instanceof Stmt\Enum_) {
            foreach ($found['node']->stmts as $statement) {
                if ($statement instanceof Stmt\EnumCase) {
                    return "{$this->use($found['name'])}::{$statement->name}";
                }
            }
        }
        if ($this->sources->isA($type, '~\\\\FormRequest$~')) {
            return "{$this->use($found['name'])}::create('/', 'POST', [" . implode(', ', $this->getRules($found['name'])) . '])';
        }
        return $this->isData($found['node']) ? $this->build($found['name'], $depth + 1) : $this->service($type, $name);
    }

    private function service(string $type, string $name): string
    {
        $this->services[$name] = $type;
        return "\${$name}";
    }

    /** Whether a class holds data, so that somebody makes it by hand, and is no service. */
    private function isData(Stmt\ClassLike $node): bool
    {
        if (!$node instanceof Stmt\Class_ || $node->isAbstract()) {
            return false;
        }
        foreach ($node->getMethod('__construct')?->params ?? [] as $param) {
            $type = Sources::nameOf($param->type);
            $class = $type === null ? null : ($this->sources->find($type)['node'] ?? null);
            if ($type === null || $param->default !== null || ($class instanceof Stmt\Enum_) || $this->sources->isRecord($type) || str_starts_with($type, 'DateTime') || ($class !== null && $this->isData($class))) {
                continue;
            }
            return false;
        }
        return $this->getPublicProperties($node) !== [] || ($node->getMethod('__construct')?->params ?? []) !== [];
    }

    /** @return array<string, Node\Param> those that have to be given, as if they were parameters */
    private function getPublicProperties(Stmt\Class_ $node): array
    {
        $found = [];
        foreach ($node->getProperties() as $property) {
            if ($property->isPublic() && !$property->isStatic() && !$property->isReadonly()) {
                $name = $property->props[0]->name->toString();
                $found[$name] = new Node\Param(new Expr\Variable($name), $property->props[0]->default, $property->type);
            }
        }
        return $found;
    }

    private function build(string $class, int $depth = 1): string
    {
        $node = $this->sources->find($class)['node'] ?? null;
        $properties = $node instanceof Stmt\Class_ && ($node->getMethod('__construct')?->params ?? []) === [] ? $this->getPublicProperties($node) : [];
        if ($properties !== [] && $depth <= 3) {
            $name = $this->variable($class);
            $lines = ["\${$name} = new {$this->use($class)}();"];
            foreach ($properties as $property => $param) {
                if ($param->default === null || ($param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null') || ($param->default instanceof Node\Scalar\String_ && $param->default->value === '')) {
                    $lines[] = "\${$name}->{$property} = {$this->value($param, $depth)};";
                }
            }
            array_push($this->before, ...$lines);
            return "\${$name}";
        }
        return 'new ' . $this->use($class) . '(' . ($depth > 3 ? '/* its values */' : implode(', ', $this->arguments($class, '__construct', $depth))) . ')';
    }

    /** @return list<string> a value for each field that a FormRequest has rules for */
    private function getRules(string $class): array
    {
        $rules = $this->sources->findMethod($class, 'rules')[0] ?? null;
        $return = $rules === null ? null : (new NodeFinder())->findFirstInstanceOf($rules->stmts ?? [], Stmt\Return_::class);
        $given = [];
        foreach ($return?->expr instanceof Expr\Array_ ? $return->expr->items : [] as $item) {
            if ($item?->key instanceof Node\Scalar\String_ && !str_contains($item->key->value, '.')) {
                $text = (new Standard())->prettyPrintExpr($item->value);
                $value = match (true) {
                    preg_match('/integer|numeric|exists:/', $text) === 1 => '1',
                    str_contains($text, 'array') => '[]',
                    str_contains($text, 'bool') => 'true',
                    str_contains($text, 'email') => "'ana@example.com'",
                    str_contains($text, 'date') => "'2026-01-01'",
                    default => "'{$item->key->value}'",
                };
                foreach (preg_match('/^(\w+)_id$/', $item->key->value, $match) === 1 ? array_keys($this->rows) : [] as $record) {
                    if (strtolower($match[1]) === strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', self::shorten($record)))) {
                        $value = $this->refer($record);
                    }
                }
                $given[] = "'{$item->key->value}' => {$value}";
            }
        }
        return $given;
    }

    private function findUser(): ?string
    {
        foreach ($this->sources->classes as $class) {
            if ($this->sources->isRecord($class['name']) && $this->sources->isA($class['name'], '~(\\\\UserInterface|\\\\Auth\\\\User|\\\\Authenticatable|\\\\IdentityInterface)$~')) {
                return $class['name'];
            }
        }
        return null;
    }

    /** @return array{list<string>, list<string>, list<string>} attributes, classes and lines of boot() that stand for the systems that are called over HTTP */
    private function writeOutside(string $class, string $method): array
    {
        $names = [];
        foreach ([$class, ...array_map(static fn (string $called) => explode('::', $called)[0], $this->reader->getCalls($class, $method))] as $one) {
            array_push($names, ...array_values($this->sources->getPropertyTypes($one)));
        }
        if (in_array('Symfony\\Contracts\\HttpClient\\HttpClientInterface', $names, true)) {
            $client = $this->use('Symfony\\Component\\HttpClient\\MockHttpClient');
            $response = $this->use('Symfony\\Component\\HttpClient\\Response\\MockResponse');
            return [
                ["#[{$this->use('TlaPhp\\Php\\Attribute\\Bind')}({$this->use('Symfony\\Contracts\\HttpClient\\HttpClientInterface')}::class, FakeHttpClient::class)]"],
                ['', '/** Answers for the systems that are called over HTTP. */', "final class FakeHttpClient extends {$client}", '{', '    public function __construct()', '    {', "        parent::__construct(fn (string \$method, string \$url, array \$options) => new {$response}('{}'));", '    }', '}'],
                [],
            ];
        }
        foreach (Effect::flatten($this->reader->read($class, $method)) as $effect) {
            if ($effect->kind === 'call' && str_starts_with($effect->text, 'Http::')) {
                $http = $this->use('Illuminate\\Support\\Facades\\Http');
                return [[], [], ["{$http}::fake(['*' => {$http}::response([])]);"]];
            }
        }
        return [[], [], []];
    }

    /** Logs the user in at the start of the process, when the method, or one that it calls, asks who it is. */
    private function writeLogin(string $class, string $method): void
    {
        $user = $this->findUser();
        $text = '';
        foreach ($user === null ? [] : ["{$class}::__construct", "{$class}::{$method}", ...$this->reader->getCalls($class, $method)] as $called) {
            [$node] = $this->sources->findMethod(...explode('::', $called)) ?? [null];
            $text .= $node === null ? '' : (new Standard())->prettyPrint([$node]) . "\n";
        }
        if ($user !== null && preg_match('/->user\(|Auth::|auth\(\)/', $text) === 1 && $this->sources->isModel($user)) {
            array_unshift($this->before, "{$this->use('Illuminate\\Support\\Facades\\Auth')}::login({$this->fetch($user)});");
        } elseif ($user !== null && preg_match('/->getUser\(|->getToken\(|[iI]sGranted\b|denyAccessUnless/', $text) === 1 && $this->sources->isEntity($user)) {
            $this->services['security'] = 'Symfony\\Bundle\\SecurityBundle\\Security';
            array_unshift($this->before, "\$security->login({$this->fetch($user)});");
        }
    }

    /**
     * @param list<string> $statements
     * @return array<string, array<string, string>> the types of the columns that SQL names, by table: a first guess
     */
    private function findTables(array $statements): array
    {
        $tables = [];
        foreach ($statements as $sql) {
            // One with several tables does not say whose the columns are.
            if (preg_match_all('/\b(?:FROM|INTO|UPDATE|JOIN)\s+[`"]?(\w+)[`"]?/i', $sql, $match) === 0) {
                continue;
            }
            $names = array_values(array_diff(array_unique($match[1]), ['SET', 'set']));
            foreach ($names as $table) {
                $tables[$table] ??= ['id' => 'integer'];
            }
            if (count($names) !== 1) {
                continue;
            }
            preg_match_all('/[`"]?\b([a-z_]\w*)[`"]?\s*(?:=|<>|!=|<=?|>=?|\bIN\b|\bIS\b)/i', $sql, $compared);
            preg_match('/INTO\s+\S+\s*\(([^)]+)\)/i', $sql, $inserted);
            preg_match('/^\s*SELECT\s+([\w`",\s]+?)\s+FROM/i', $sql, $selected);
            $columns = [...$compared[1], ...explode(',', $inserted[1] ?? ''), ...explode(',', $selected[1] ?? '')];
            foreach (array_filter(array_map(static fn (string $column) => trim($column, " \n\r\t`\""), $columns), static fn (string $column) => preg_match('/^(?!\d|(and|or|not|null|on|distinct)$)\w+$/i', $column) === 1) as $column) {
                $isNumber = preg_match(self::NUMBER, $column) === 1 || str_ends_with($column, '_id') || preg_match('/\b' . $column . '\s*[-+<>]/', $sql) === 1;
                $tables[$names[0]][$column] ??= $isNumber ? 'integer' : (preg_match('/(_at|_on|date|time)$/i', $column) === 1 ? 'datetime' : 'string');
            }
        }
        return $tables;
    }

    /**
     * @param array<string, array<string, string>> $tables
     * @return list<string>
     */
    private function writeCheck(array $tables): array
    {
        $user = $this->findUser();
        $record = null;
        foreach (array_keys($this->rows) as $one) {
            if ($one !== $user && ($record === null || (!isset($this->kept[$record]) && isset($this->kept[$one])))) {
                $record = $one;
            }
        }
        $record ??= array_key_first($this->rows);
        $lines = ['    /** What must be true when everybody has finished, in whatever order they ran. */', '    #[AtEnd]'];
        $columns = $record === null ? [] : $this->getColumns($record);
        $column = $columns[0] ?? 'total';
        $number = array_values(preg_grep(self::NUMBER, $columns) ?: [])[0] ?? null;
        if ($record !== null && $this->sources->isEntity($record)) {
            $manager = $this->use('Doctrine\\ORM\\EntityManagerInterface');
            $lines[] = "    public function holds({$manager} \$em): bool";
            $example = isset($this->kept[$record])
                ? "\$em->getRepository({$this->use($record)}::class)->count(['{$column}' => ...]) <= 1"
                : "\$em->getRepository({$this->use($record)}::class)->count([]) === 1";
        } else {
            $lines[] = '    public function holds(): bool';
            $example = match (true) {
                $record === null => "Model::rows('" . (array_key_first($tables) ?? 'orders') . "')[0]['" . (array_search('integer', array_slice($tables[array_key_first($tables) ?? ''] ?? [], 1), true) ?: 'total') . "'] >= 0",
                $this->sources->isA($record, '~yii~i') => "{$this->use($record)}::find()->count() === 1",
                $number !== null => "{$this->use($record)}::where('{$number}', '<', 0)->doesntExist()",
                default => "{$this->use($record)}::count() === 1",
            };
        }
        return [...$lines, '    {', '        // It is false until you say what must hold, so that the first run shows the steps. For example:', "        // return {$example};", '        return false;', '    }'];
    }

    /** @return list<string> the properties or columns that a row of this class may be given */
    private function getColumns(string $record): array
    {
        $found = $this->sources->find($record);
        $columns = [];
        if ($found !== null && $this->sources->isEntity($record)) {
            $places = [...$found['node']->getProperties(), ...array_filter($found['node']->getMethod('__construct')?->params ?? [], static fn (Node\Param $param) => $param->flags !== 0)];
            foreach ($places as $property) {
                if (Sources::hasAttribute($property, '~\\\\(Column|ManyToOne|OneToOne)$~') && !Sources::hasAttribute($property, '~\\\\(Id|GeneratedValue)$~')) {
                    $columns[] = $property instanceof Node\Param ? (string) $property->var->name : $property->props[0]->name->toString();
                }
            }
        } elseif ($found !== null) {
            $columns = $this->sources->getMigrated($record);
            foreach ($columns === [] ? $found['node']->getProperties() : [] as $property) {
                $default = $property->props[0]->default;
                if (in_array($property->props[0]->name->toString(), ['fillable', 'casts'], true) && $default instanceof Expr\Array_) {
                    foreach ($default->items as $item) {
                        $value = $item?->key ?? $item?->value;
                        if ($value instanceof Node\Scalar\String_) {
                            $columns[] = $value->value;
                        }
                    }
                }
            }
        }
        // A class that says nothing of its columns, such as an active record of Yii: the table does.
        $table = $columns === [] ? $this->findTable($record) : null;
        return array_values(array_unique($table === null ? $columns : array_diff(array_map(strval(...), array_keys($this->tables[$table])), ['id'])));
    }

    /** The table that a record is most likely in, by its name. */
    private function findTable(string $record): ?string
    {
        $name = str_replace('_', '', strtolower(self::shorten($record)));
        foreach (array_keys($this->tables) as $table) {
            if (str_replace('_', '', strtolower($this->singular((string) $table))) === $name) {
                return (string) $table;
            }
        }
        return null;
    }
}
