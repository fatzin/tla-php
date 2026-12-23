<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TlaPhp\Error\TlaError;
use TlaPhp\Php\ScenarioRunner;

/** The routes that an application answers to, as its own router says, with those first where the order of two requests may matter. */
final class Routes
{
    public function __construct(private readonly string $root)
    {
    }

    /**
     * Starts the application, as a scenario does, and asks its router, and which tables there are.
     *
     * @return array{routes: list<array<string, mixed>>, tables: array<string, array<string, array<string, mixed>>>, schema: ?string, notes: list<string>, problem: ?string}
     */
    public function read(): array
    {
        $result = ['routes' => [], 'tables' => [], 'schema' => null, 'notes' => [], 'problem' => null];
        foreach ([null, ...$this->findSchemas()] as $schema) {
            $code = $schema === null ? '' : 'public function setUp(): void { Model::schema(' . var_export($schema, true) . '); }';
            $ask = $schema === null ? "\\TlaPhp\\note('routes: ' . json_encode(App::routes(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));" : '';
            [, $notes, $problem] = self::run($this->root, <<<PHP
                <?php
                namespace TlaPhpProbe;
                use TlaPhp\Php\{App, Model};
                use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
                #[Scenario]
                final class Probe
                {
                    {$code}
                    #[Process] public function look(App \$app): void
                    {
                        {$ask}
                        \$tables = [];
                        foreach (\TlaPhp\op('tables') as \$table) { \$tables[\$table] = \TlaPhp\op('columns', \$table)['columns']; }
                        \\TlaPhp\\note('tables: ' . json_encode(\$tables, JSON_THROW_ON_ERROR));
                    }
                    #[AtEnd] public function tell(): bool { return true; }
                }
                PHP);
            foreach ($notes as $index => $note) {
                foreach (['routes', 'tables'] as $what) {
                    if (str_starts_with($note, "{$what}: ")) {
                        unset($notes[$index]);
                        $result[$what] = json_decode(substr($note, 8), true, 512, JSON_THROW_ON_ERROR);
                    }
                }
            }
            if ($schema === null) {
                [$result['notes'], $result['problem']] = [array_values($notes), $problem];
            } else {
                $result['schema'] = $schema;
            }
            // Where a framework notes what it has run.
            $result['tables'] = array_diff_key($result['tables'], ['migrations' => 1, 'migration' => 1, 'phinxlog' => 1, 'cake_migrations' => 1, 'cake_seeds' => 1, 'doctrine_migration_versions' => 1]);
            if ($result['tables'] !== [] || $result['problem'] !== null) {
                break;
            }
        }
        $result['schema'] = $result['tables'] === [] ? null : $result['schema'];
        return $result;
    }

    /** @return list<string> files that make tables, from the root: for an application that has no migrations */
    private function findSchemas(): array
    {
        $found = [];
        foreach (['', 'database/', 'db/', 'sql/', 'schema/', 'config/', 'config/schema/', 'data/', 'docker/', 'docs/', 'app/Database/', 'resources/'] as $directory) {
            foreach (glob("{$this->root}/{$directory}*.sql") ?: [] as $file) {
                $count = preg_match_all('/^\s*CREATE\s+TABLE\b/im', (string) file_get_contents($file, false, null, 0, 4_000_000));
                if ($count > 0) {
                    $found[substr($file, strlen($this->root) + 1)] = $count;
                }
            }
        }
        arsort($found);
        return array_slice(array_map(strval(...), array_keys($found)), 0, 3);
    }

    /**
     * Runs the text of a scenario on the project.
     *
     * @return array{?\TlaPhp\Php\Run\World\ScenarioReport, list<string>, ?string} the report, its notes, and what went wrong
     */
    public static function run(string $root, string $text): array
    {
        $directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = "{$directory}/Probe.php";
        file_put_contents($file, $text);
        try {
            foreach ((new ScenarioRunner($file, null, [], 2000, null, $root))->run() as $report) {
                if ($report instanceof TlaError) {
                    return [null, [], str_replace("{$root}/", '', $report->getMessage())];
                }
                return [$report, array_values($report->notes), $report->status === 'ok' ? null : $report->problem];
            }
            return [null, [], 'It did not run'];
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * What the attributes of a resource of API Platform say of one of its operations: its processor or provider, its input and who may do it.
     *
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private static function readOperation(array $route, Sources $sources): array
    {
        $found = is_string($route['resource'] ?? null) ? $sources->find($route['resource']) : null;
        if ($found === null) {
            return $route;
        }
        $read = static function (Node\Attribute|Expr\New_ $node): array {
            $values = [];
            foreach ($node->args as $index => $arg) {
                if ($arg instanceof Node\Arg) {
                    $values[$arg->name?->toString() ?? $index] = $arg->value;
                }
            }
            return $values;
        };
        $name = static fn (?Expr $value): ?string => match (true) {
            $value instanceof Node\Scalar\String_ => $value->value,
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name => $value->class->toString(),
            default => null,
        };
        $kind = static fn (Node $class): ?string => $class instanceof Node\Name && preg_match('~^ApiPlatform\\\\Metadata\\\\(\w+)$~', $class->toString(), $match) === 1 ? $match[1] : null;
        // Each operation with what its resource says for all of them.
        [$operations, $common] = [[], []];
        foreach ($found['node']->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($kind($attribute->name) === 'ApiResource') {
                    $common = $read($attribute);
                    $list = $common['operations'] ?? null;
                    foreach ($list instanceof Expr\Array_ ? $list->items : [] as $item) {
                        if ($item?->value instanceof Expr\New_ && ($one = $kind($item->value->class)) !== null) {
                            $operations[] = [$one, $read($item->value) + $common];
                        }
                    }
                } elseif (($one = $kind($attribute->name)) !== null) {
                    $operations[] = [$one, $read($attribute) + $common];
                }
            }
        }
        $verbs = ['Get' => 'GET', 'GetCollection' => 'GET', 'Post' => 'POST', 'Put' => 'PUT', 'Patch' => 'PATCH', 'Delete' => 'DELETE'];
        $isList = str_ends_with((string) ($route['operation'] ?? ''), '_collection');
        $best = null;
        foreach ($operations as [$one, $values]) {
            if (($verbs[$one] ?? $name($values['method'] ?? null)) !== $route['method']) {
                continue;
            }
            $template = $name($values['uriTemplate'] ?? null);
            $weight = match (true) {
                $name($values['name'] ?? null) === ($route['operation'] ?? '') => 3,
                $template !== null => str_ends_with($route['path'], (string) preg_replace('/\.\{_format\}$|\{\._format\}$/', '', $template)) ? 2 : -1,
                default => ($one === 'GetCollection') === $isList ? 1 : 0,
            };
            if ($weight >= 0 && ($best === null || $weight > $best[0])) {
                $best = [$weight, $values];
            }
        }
        $values = $best[1] ?? $common;
        foreach (['processor', 'provider', 'input', 'security'] as $what) {
            $route[$what] = $name($values[$what] ?? null);
        }
        $isRead = in_array($route['method'], ['GET', 'HEAD'], true);
        $own = $route[$isRead ? 'provider' : 'processor'];
        if ($own !== null && $sources->find($own) !== null) {
            $route['code'] = $own . ($isRead ? '::provide' : '::process');
        }
        return $route;
    }

    /**
     * @param list<array<string, mixed>> $routes
     * @return list<array{method: string, path: string, name: string, class: ?string, function: ?string, code: string, weight: int, reasons: list<array{text: string, option: ?string, line: int}>, about: array<string, mixed>}>
     */
    public function weigh(array $routes, Sources $sources, EffectReader $reader): array
    {
        $hints = new Hints($sources, $reader);
        $weighed = [];
        foreach ($routes as $route) {
            $route = self::readOperation($route, $sources);
            [$class, $function] = self::locate((string) $route['code'], $sources);
            $reasons = [];
            $weight = 0;
            $isSafe = in_array($route['method'], ['GET', 'HEAD', 'OPTIONS'], true);
            if ($class !== null) {
                foreach ($hints->look($class, (string) $function) as [$one, $text, $option, $line]) {
                    $weight += $one;
                    $reasons[] = ['text' => $text, 'option' => $option, 'line' => $line];
                }
                if ($isSafe) {
                    // One that answers GET seldom writes: its code is that of other routes too.
                    $weight = intdiv($weight + 2, 3);
                }
                if ($reasons !== [] && !$isSafe && preg_match(Hints::MONEY, "{$route['path']} {$class} {$function}") === 1) {
                    $weight += 4;
                }
            }
            $weighed[] = ['method' => $route['method'], 'path' => $route['path'], 'name' => $route['name'], 'class' => $class, 'function' => $function, 'code' => (string) $route['code'], 'isSafe' => $isSafe, 'weight' => $weight, 'reasons' => $reasons, 'about' => array_diff_key($route, ['method' => 1, 'path' => 1, 'name' => 1, 'code' => 1])];
        }
        usort($weighed, static fn (array $a, array $b) => [$b['weight'], $a['isSafe'], $b['class'] !== null, $a['path'], $a['method']] <=> [$a['weight'], $b['isSafe'], $a['class'] !== null, $b['path'], $b['method']]);
        return $weighed;
    }

    /** @return array{?string, ?string} the class of the project and its method that answer */
    public static function locate(string $code, Sources $sources): array
    {
        if (str_ends_with($code, '.php') && is_file("{$sources->root}/{$code}")) {
            $page = $sources->addPage($code);
            return $page === null ? [null, null] : [$page, '__invoke'];
        }
        if (preg_match('/^\\\\?([\w\\\\]+)(?:(?:::|@)(\w+))?$/', $code, $match) !== 1) {
            return [null, null];
        }
        $class = $sources->find($match[1])['name'] ?? null;
        if ($class === null) {
            return [null, null];
        }
        foreach (isset($match[2]) ? [$match[2]] : ['__invoke', 'handle', 'process'] as $method) {
            if ($sources->findMethod($class, $method) !== null) {
                return [$class, $method];
            }
        }
        return [null, null];
    }
}
