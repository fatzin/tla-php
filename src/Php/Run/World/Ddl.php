<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Reads the statements that make the tables of an application: CREATE TABLE, ALTER TABLE, CREATE INDEX and their like,
 * of MySQL and of PostgreSQL. They come from migrations, whatever wrote those, and from files such as schema.sql.
 */
final class Ddl
{
    /** Words that may follow a column and belong to where it is, or to how it is shown or stored. */
    private const array IGNORED = ['first', 'invisible', 'visible', 'zerofill', 'signed', 'virtual', 'stored', 'persistent', 'deferrable', 'validate', 'enforced', 'storage', 'compression'];

    /** @var list<array{string, string}> the kind of each word, and the word */
    private array $tokens = [];
    private int $at = 0;
    /** @var list<string> what is not modelled of the statements so far */
    private array $notes = [];
    /** @var array<string, list<string>> the types that CREATE TYPE made, by name */
    private array $enums = [];

    public function __construct(private readonly Database $database, private readonly bool $isPostgres)
    {
    }

    /** Whether a statement says how tables are, and not what is in them. */
    public static function isOne(string $sql): bool
    {
        return preg_match('~^(?:\s+|--[^\n]*(?:\n|$)|#[^\n]*(?:\n|$)|/\*(?!!).*?\*/)*(?:/\*!\d*\s*)?(create|alter|drop|rename\s+table|comment\s+on|do(?=\s+(?:language\s+\w+\s+)?\$)|grant|revoke|use|lock\s+tables|unlock\s+tables|delimiter)\b~is', $sql) === 1;
    }

    /**
     * The statements of a file, without comments.
     *
     * @return list<string>
     */
    public static function split(string $script): array
    {
        $statements = [];
        [$text, $end] = ['', ';'];
        for ($at = 0; $at < strlen($script); $at += strlen($match[0])) {
            if (preg_match('~\Gdelimiter[ \t]+(\S+)[^\n]*~i', $script, $match, 0, $at) === 1 && trim($text) === '') {
                $end = $match[1];
            } elseif (substr_compare($script, $end, $at, strlen($end)) === 0) {
                $match = [$end];
                $statements[] = trim($text);
                $text = '';
            } elseif (preg_match('~\G(?:--[^\n]*|#[^\n]*|/\*(?!!).*?\*/)~s', $script, $match, 0, $at) === 1) {
                $text .= ' ';
            } elseif (preg_match('~\G(?:\'(?:[^\'\\\\]|\'\'|\\\\.)*\'|"(?:[^"\\\\]|""|\\\\.)*"|`[^`]*`|\$(\w*)\$.*?\$\1\$|\w+|.)~s', $script, $match, 0, $at) === 1) {
                $text .= $match[0];
            } else {
                throw new NotModelled('This SQL is not understood near `' . substr($script, $at, 30) . '`');
            }
        }
        $statements[] = trim($text);
        return array_values(array_filter($statements, static fn (string $statement) => $statement !== ''));
    }

    /**
     * The statements of a text that is sent as one, such as that of DB::unprepared(). The body of a trigger or a procedure of MySQL has its own
     * semicolons, up to its END.
     *
     * @return list<string>
     */
    public static function pieces(string $sql): array
    {
        if (!str_contains(rtrim($sql, "; \n\r\t"), ';')) {
            return [$sql];
        }
        [$pieces, $open] = [[], 0];
        foreach (self::split($sql) as $statement) {
            // mysqldump writes /*!50003 CREATE*/ /*!50003 TRIGGER ... END */.
            $words = trim((string) preg_replace('~/\*!\d*|\*/~', '', $statement));
            if ($open > 0) {
                $pieces[array_key_last($pieces)] .= "; {$statement}";
                $open += preg_match('/^(?:\w+\s*:\s*)?begin\b/i', $words) === 1 ? 1 : (preg_match('/^end(?!\s+(?:if|loop|while|case|repeat)\b)(?:\s+\w+)?$/i', $words) === 1 ? -1 : 0);
                continue;
            }
            $pieces[] = $statement;
            $open = preg_match('/^create\b[^(]*?\b(?:trigger|procedure|function|event)\b.*\bbegin\b/is', (string) preg_replace('/\$(\w*)\$.*?\$\1\$/s', '', $words)) === 1 ? 1 : 0;
        }
        return $pieces;
    }

    /** @return list<string> what the statement says that the model leaves out */
    public function run(string $sql): array
    {
        $this->notes = [];
        $this->read($sql);
        if ($this->accept('create')) {
            $this->create();
        } elseif ($this->accept('alter', 'table')) {
            $this->alter();
        } elseif ($this->accept('drop')) {
            $this->drop();
        } elseif ($this->accept('do')) {
            $this->notes[] = 'WARNING: a DO block of the database is not run, so what it makes is missing';
        } elseif ($this->accept('rename', 'table')) {
            do {
                $from = $this->table();
                $this->expect('to');
                $this->renameTable($from, $this->table());
            } while ($this->accept(','));
        }
        // The rest gives rights, chooses a database or describes something.
        return $this->notes;
    }

    private function create(): void
    {
        $this->accept('or', 'replace');
        $isTemporary = $this->accept('temporary') || $this->accept('temp');
        $this->accept('unlogged');
        if ($this->accept('table')) {
            if ($isTemporary) {
                throw new NotModelled('Temporary tables are not modelled');
            }
            $this->createTable();
            return;
        }
        // Who made a trigger or a view, and how it runs, stand before what it is: mysqldump writes that.
        if ($this->is('definer') || $this->is('algorithm') || $this->is('sql')) {
            while ($this->at < count($this->tokens) && !$this->is('view') && !$this->is('trigger') && !$this->is('procedure') && !$this->is('function') && !$this->is('event')) {
                $this->at++;
            }
        }
        $isUnique = $this->accept('unique');
        $this->accept('fulltext') || $this->accept('spatial') || $this->accept('clustered');
        if ($this->accept('index')) {
            $this->accept('concurrently');
            $this->accept('if', 'not', 'exists');
            $name = $this->is('on') ? null : $this->name();
            $this->expect('on');
            $this->accept('only');
            $table = $this->table();
            $this->accept('using') && $this->name();
            [$columns, $isPlain] = $this->indexed();
            for (; $this->at < count($this->tokens); $this->at++) {
                $isPlain = $isPlain && !$this->is('where');
            }
            $this->addIndex($table, $isUnique ? 'unique' : 'index', $name, $columns, $isPlain);
        } elseif ($this->accept('type')) {
            $name = $this->table();
            if ($this->accept('as', 'enum')) {
                $this->enums[strtolower($name)] = $this->arguments();
            }
        } elseif ($this->is('view') || $this->is('trigger') || $this->is('materialized') || $this->is('procedure') || $this->is('function') || $this->is('event') || $this->is('rule')) {
            $kind = $this->tokens[$this->at++][1];
            $this->accept('if', 'not', 'exists');
            $this->notes[] = "The {$kind} " . $this->table() . ' of the database is not modelled';
        }
    }

    private function createTable(): void
    {
        $isOptional = $this->accept('if', 'not', 'exists');
        $table = $this->table();
        if (isset($this->database->schema[$table]) && $this->database->schema[$table]['columns'] !== null) {
            if ($isOptional) {
                return;
            }
            throw new DatabaseFailure('table', "SQLSTATE[42S01]: Base table or view already exists: 1050 Table '{$table}' already exists", '42S01');
        }
        if ($this->accept('like')) {
            $other = $this->database->schema[$this->table()] ?? throw new NotModelled("The table that {$table} is like is not there");
            $this->put($table, ['foreign' => []] + $other);
            return;
        }
        if (!$this->accept('(')) {
            throw new NotModelled("The table {$table} is made from a query, which is not modelled");
        }
        $this->put($table, ['columns' => [], 'id' => null, 'unique' => [], 'foreign' => [], 'names' => []]);
        // The collation of the table comes after the columns that have it.
        $collation = null;
        for ([$depth, $at] = [1, $this->at]; $at < count($this->tokens); $at++) {
            $depth += $this->tokens[$at] === ['symbol', '('] ? 1 : ($this->tokens[$at] === ['symbol', ')'] ? -1 : 0);
            if ($depth === 0 && strtolower($this->tokens[$at][1]) === 'collate') {
                $collation = $this->tokens[$at + 1][1] === '=' ? $this->tokens[$at + 2][1] : $this->tokens[$at + 1][1];
            }
        }
        do {
            if ($this->is(')')) {
                break;
            }
            if (!$this->constraint($table)) {
                $this->column($table, $this->name(), $collation);
            }
        } while ($this->accept(','));
        $this->expect(')');
        $this->database->schema[$table]['shown'] = array_filter(['collation' => $collation]);
        for (; $this->at < count($this->tokens); $this->at++) {
            if ($this->accept('comment')) {
                $this->accept('=');
                $this->database->schema[$table]['shown']['comment'] = (string) $this->tokens[$this->at][1];
            } elseif ($this->accept('auto_increment')) {
                $this->accept('=');
                $this->database->state['next'][$table] = (int) $this->tokens[$this->at][1];
            } elseif ($this->is('inherits') || $this->is('select')) {
                throw new NotModelled("{$this->tokens[$this->at][1]} in CREATE TABLE is not modelled");
            }
        }
    }

    private function alter(): void
    {
        $isOptional = $this->accept('if', 'exists');
        $this->accept('only');
        $table = $this->table();
        if (!isset($this->database->schema[$table])) {
            if ($isOptional) {
                return;
            }
            throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$table}' doesn't exist", '42S02');
        }
        do {
            if ($this->accept('add')) {
                if ($this->constraint($table)) {
                    continue;
                }
                $this->accept('column');
                $isOptional = $this->accept('if', 'not', 'exists');
                $isList = $this->accept('(');
                do {
                    $name = $this->name();
                    if ($isOptional && isset($this->database->schema[$table]['columns'][$name])) {
                        $this->skip();
                        continue;
                    }
                    $this->column($table, $name);
                } while ($isList && $this->accept(','));
                $isList && $this->expect(')');
            } elseif ($this->accept('drop')) {
                $this->dropFrom($table);
            } elseif ($this->accept('modify')) {
                $this->accept('column');
                $this->column($table, $this->name());
            } elseif ($this->accept('change')) {
                $this->accept('column');
                $old = $this->name();
                $new = $this->name();
                $this->renameColumn($table, $old, $new);
                $this->column($table, $new);
            } elseif ($this->accept('alter')) {
                $this->accept('column');
                $this->alterColumn($table, $this->name());
            } elseif ($this->accept('rename')) {
                if ($this->accept('column')) {
                    $old = $this->name();
                    $this->expect('to');
                    $this->renameColumn($table, $old, $this->name());
                } elseif ($this->accept('index') || $this->accept('key') || $this->accept('constraint')) {
                    $old = $this->name();
                    $this->expect('to');
                    $new = $this->name();
                    $names = $this->database->schema[$table]['names'] ?? [];
                    if (isset($names[$old])) {
                        $names[$new] = $names[$old];
                        unset($names[$old]);
                        $this->database->schema[$table]['names'] = $names;
                    }
                } elseif ($this->accept('to') || $this->accept('as')) {
                    $new = $this->table();
                    $this->renameTable($table, $new);
                    $table = $new;
                } else {
                    // RENAME a TO b, of PostgreSQL.
                    $old = $this->name();
                    $this->expect('to');
                    $this->renameColumn($table, $old, $this->name());
                }
            } elseif ($this->accept('auto_increment')) {
                $this->accept('=');
                $this->database->state['next'][$table] = (int) $this->tokens[$this->at++][1];
            } else {
                // How it is stored, and whose it is.
                $this->skip();
            }
        } while ($this->accept(','));
    }

    private function alterColumn(string $table, string $name): void
    {
        $column = $this->database->schema[$table]['columns'][$name] ?? throw new NotModelled("The table {$table} has no column {$name}");
        if ($this->accept('set', 'default')) {
            $column['default'] = $this->default($name);
        } elseif ($this->accept('drop', 'default')) {
            $column['default'] = null;
        } elseif ($this->accept('set', 'not', 'null')) {
            $column['nullable'] = false;
        } elseif ($this->accept('drop', 'not', 'null')) {
            $column['nullable'] = true;
        } elseif ($this->accept('type') || $this->accept('set', 'data', 'type')) {
            $start = $this->at;
            $column = ['nullable' => $column['nullable'], 'default' => $column['default']] + $this->type($name, null)[0];
            $column['shown'] = $this->show($start, false);
            $this->skip();
        } else {
            // ADD GENERATED AS IDENTITY and DROP IDENTITY: the key gets the next number in any case.
            $this->skip();
        }
        $this->database->schema[$table]['columns'][$name] = $column;
    }

    private function dropFrom(string $table): void
    {
        $schema = &$this->database->schema[$table];
        if ($this->accept('primary', 'key')) {
            $this->forgetName($table, 'PRIMARY');
            return;
        }
        if ($this->accept('index') || $this->accept('key') || $this->accept('foreign', 'key') || $this->accept('constraint') || $this->accept('check')) {
            $this->accept('if', 'exists');
            $this->forgetName($table, $this->name());
            $this->accept('cascade') || $this->accept('restrict');
            return;
        }
        $this->accept('column');
        $isOptional = $this->accept('if', 'exists');
        $name = $this->name();
        $this->accept('cascade') || $this->accept('restrict');
        if (!isset($schema['columns'][$name])) {
            if ($isOptional) {
                return;
            }
            throw new DatabaseFailure('column', "SQLSTATE[42000]: Syntax error or access violation: 1091 Can't DROP '{$name}'; check that column/key exists", '42000');
        }
        unset($schema['columns'][$name]);
        // MySQL takes it out of the keys that have it, and PostgreSQL drops those.
        $unique = [];
        foreach ($schema['unique'] as $key) {
            $rest = array_values(array_diff($key, [$name]));
            if ($rest !== $key && ($this->isPostgres || $rest === [])) {
                continue;
            }
            $unique[] = $rest;
        }
        $schema['unique'] = $unique;
        $schema['foreign'] = array_values(array_filter($schema['foreign'], static fn (array $foreign) => $foreign['column'] !== $name));
        $schema['id'] = $schema['id'] === $name ? null : $schema['id'];
        foreach ($this->database->state['tables'][$table] ?? [] as $key => $_) {
            unset($this->database->state['tables'][$table][$key][$name]);
        }
    }

    private function forgetName(string $table, string $name): void
    {
        $schema = &$this->database->schema[$table];
        $entry = $schema['names'][$name] ?? ($this->isPostgres && $name === "{$table}_pkey" ? $schema['names']['PRIMARY'] ?? null : null);
        unset($schema['names'][$name]);
        if ($entry === null) {
            return;
        }
        [$kind, $columns] = $entry;
        if ($kind === 'foreign') {
            $schema['foreign'] = array_values(array_filter($schema['foreign'], static fn (array $foreign) => $foreign['column'] !== $columns[0] || $foreign['table'] !== $columns[1]));
        } elseif ($kind === 'primary' && count($columns) === 1) {
            $schema['id'] = null;
        } elseif ($kind === 'primary' || $kind === 'unique') {
            $schema['unique'] = array_values(array_filter($schema['unique'], static fn (array $key) => $key !== $columns));
        }
    }

    private function drop(): void
    {
        if ($this->accept('table')) {
            $isOptional = $this->accept('if', 'exists');
            do {
                $table = $this->table();
                if (!isset($this->database->schema[$table]) && !$isOptional) {
                    throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1051 Unknown table '{$table}'", '42S02');
                }
                unset($this->database->schema[$table], $this->database->state['tables'][$table], $this->database->state['next'][$table], $this->database->state['row'][$table]);
            } while ($this->accept(','));
        } elseif ($this->accept('index')) {
            $this->accept('concurrently');
            $this->accept('if', 'exists');
            $name = $this->table();
            if ($this->accept('on')) {
                $this->forgetName($this->table(), $name);
                return;
            }
            foreach (array_keys($this->database->schema) as $table) {
                if (isset($this->database->schema[$table]['names'][$name])) {
                    $this->forgetName((string) $table, $name);
                }
            }
        } elseif ($this->accept('type')) {
            $this->accept('if', 'exists');
            unset($this->enums[strtolower($this->table())]);
        }
    }

    private function renameTable(string $from, string $to): void
    {
        $this->put($to, $this->database->schema[$from] ?? throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$from}' doesn't exist", '42S02'));
        foreach (['tables', 'next', 'row'] as $part) {
            if (isset($this->database->state[$part][$from])) {
                $this->database->state[$part][$to] = $this->database->state[$part][$from];
                unset($this->database->state[$part][$from]);
            }
        }
        unset($this->database->schema[$from]);
        foreach ($this->database->schema as $table => $schema) {
            foreach ($schema['foreign'] as $index => $foreign) {
                if ($foreign['table'] === $from) {
                    $this->database->schema[$table]['foreign'][$index]['table'] = $to;
                }
            }
        }
    }

    private function renameColumn(string $table, string $old, string $new): void
    {
        $schema = &$this->database->schema[$table];
        if ($old === $new) {
            return;
        }
        if (!isset($schema['columns'][$old])) {
            throw new DatabaseFailure('column', "SQLSTATE[42S22]: Column not found: 1054 Unknown column '{$old}' in '{$table}'", '42S22');
        }
        $rename = static fn (string $name): string => $name === $old ? $new : $name;
        $schema['columns'] = array_combine(array_map(static fn (int|string $name): string => $rename((string) $name), array_keys($schema['columns'])), $schema['columns']);
        $schema['id'] = $schema['id'] === null ? null : $rename($schema['id']);
        $schema['unique'] = array_map(static fn (array $key) => array_map($rename, $key), $schema['unique']);
        foreach ($schema['foreign'] as $index => $foreign) {
            $schema['foreign'][$index]['column'] = $rename($foreign['column']);
        }
        foreach ($schema['names'] ?? [] as $name => [$kind, $columns]) {
            $schema['names'][$name] = [$kind, $kind === 'foreign' ? [$rename($columns[0]), $columns[1]] : array_map($rename, $columns)];
        }
        foreach ($this->database->schema as $other => $of) {
            foreach ($of['foreign'] as $index => $foreign) {
                if ($foreign['table'] === $table && $foreign['on'] === $old) {
                    $this->database->schema[$other]['foreign'][$index]['on'] = $new;
                }
            }
        }
        foreach ($this->database->state['tables'][$table] ?? [] as $key => $row) {
            $this->database->state['tables'][$table][$key] = array_combine(array_map(static fn (int|string $name): string => $rename((string) $name), array_keys($row)), $row);
        }
    }

    /** @param array<string, mixed> $schema */
    private function put(string $table, array $schema): void
    {
        $this->database->schema[$table] = $schema;
        $this->database->state['tables'][$table] ??= [];
        $this->database->state['next'][$table] ??= 1;
        $this->database->state['row'][$table] ??= 1;
    }

    /** Reads a key or a check of a table, when there is one here. */
    private function constraint(string $table): bool
    {
        $start = $this->at;
        $name = null;
        if ($this->accept('constraint')) {
            $name = $this->is('primary') || $this->is('unique') || $this->is('foreign') || $this->is('check') ? null : $this->name();
        }
        if ($this->accept('primary', 'key')) {
            $this->accept('using') && $this->name();
            $this->is('(') || $this->name();
            [$columns] = $this->indexed();
            $this->addPrimary($table, $columns);
        } elseif ($this->accept('unique')) {
            $this->accept('key') || $this->accept('index');
            $this->accept('nulls', 'not', 'distinct');
            $name = $this->is('(') || $this->is('using') ? $name : $this->name();
            $this->accept('using') && $this->name();
            [$columns, $isPlain] = $this->indexed();
            $this->addIndex($table, 'unique', $name, $columns, $isPlain);
        } elseif ($this->accept('foreign', 'key')) {
            $name = $this->is('(') ? $name : $this->name();
            [$columns] = $this->indexed();
            $this->references($table, $columns, $name);
        } elseif ($this->accept('check')) {
            $this->group();
            $this->notes[] = "The check of the table {$table}" . ($name === null ? '' : " ({$name})") . ' is not modelled';
        } elseif ($this->is('exclude')) {
            $this->notes[] = "An exclusion constraint of the table {$table} is not modelled";
            $this->skip();
        } elseif (in_array(strtolower($this->tokens[$this->at][1] ?? ''), ['key', 'index', 'fulltext', 'spatial'], true) && $this->tokens[$this->at][0] === 'name' && $this->isIndex()) {
            $this->accept('fulltext') || $this->accept('spatial');
            $this->accept('key') || $this->accept('index');
            $name = $this->is('(') || $this->is('using') ? null : $this->name();
            $this->accept('using') && $this->name();
            [$columns, $isPlain] = $this->indexed();
            $this->addIndex($table, 'index', $name, $columns, $isPlain);
        } else {
            $this->at = $start;
            return false;
        }
        while ($this->at < count($this->tokens) && !$this->is(',') && !$this->is(')')) {
            $this->is('(') ? $this->group() : $this->at++;
        }
        return true;
    }

    /** `key (a)` and `key name (a)` are an index, and `key varchar(10)` is a column with that name. */
    private function isIndex(): bool
    {
        $next = $this->tokens[$this->at + 1] ?? ['', ''];
        if ($next === ['symbol', '('] || in_array(strtolower($next[1]), ['key', 'index', 'using'], true)) {
            return true;
        }
        return ($this->tokens[$this->at + 2] ?? null) === ['symbol', '('] && ($this->tokens[$this->at + 3][0] ?? '') !== 'number' && ($next[0] === 'quoted' || !in_array(strtolower($next[1]), ['enum', 'set'], true));
    }

    /** @param list<string> $columns */
    private function addPrimary(string $table, array $columns): void
    {
        $schema = &$this->database->schema[$table];
        $schema['names']['PRIMARY'] = ['primary', $columns];
        if (count($columns) === 1) {
            $schema['id'] = $columns[0];
        } elseif (!in_array($columns, $schema['unique'], true)) {
            $schema['unique'][] = $columns;
        }
        foreach ($columns as $column) {
            if (isset($schema['columns'][$column])) {
                $schema['columns'][$column]['nullable'] = false;
            }
        }
    }

    /** @param list<string> $columns */
    private function addIndex(string $table, string $kind, ?string $name, array $columns, bool $isPlain): void
    {
        if (!isset($this->database->schema[$table])) {
            throw new DatabaseFailure('table', "SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$table}' doesn't exist", '42S02');
        }
        $schema = &$this->database->schema[$table];
        $name ??= $this->isPostgres ? "{$table}_" . implode('_', $columns) . ($kind === 'unique' ? '_key' : '_idx') : ($columns[0] ?? 'functional_index');
        for ([$free, $number] = [$name, $this->isPostgres ? 1 : 2]; isset($schema['names'][$free]); $number++) {
            $free = $this->isPostgres ? "{$name}{$number}" : "{$name}_{$number}";
        }
        if ($kind === 'unique' && !$isPlain) {
            $this->notes[] = "The unique index {$free} of {$table} is of a part of the rows or of an expression, which is not modelled: rows that it refuses are accepted";
            return;
        }
        $schema['names'][$free] = [$kind, $columns];
        if ($kind === 'unique' && !in_array($columns, $schema['unique'], true)) {
            $schema['unique'][] = $columns;
        }
    }

    /** @param list<string> $columns */
    private function references(string $table, array $columns, ?string $name): void
    {
        $this->expect('references');
        $other = $this->table();
        $on = $this->is('(') ? $this->indexed()[0] : [$this->database->schema[$other]['id'] ?? 'id'];
        $delete = null;
        while ($this->at < count($this->tokens) && !$this->is(',') && !$this->is(')')) {
            if ($this->accept('on', 'delete')) {
                $delete = strtolower($this->tokens[$this->at++][1]);
                if ($delete === 'set' || $delete === 'no') {
                    $delete .= ' ' . strtolower($this->tokens[$this->at++][1]);
                }
            } elseif (in_array(strtolower($this->tokens[$this->at][1]), ['not', 'null', 'default', 'comment', 'unique', 'primary', 'check', 'generated', 'after', 'constraint', 'collate'], true)) {
                break;
            } else {
                $this->at++;
            }
        }
        $schema = &$this->database->schema[$table];
        if (count($columns) !== 1) {
            $this->notes[] = "A foreign key of {$table} with more than one column is not modelled";
            return;
        }
        $schema['names'][$name ?? ($this->isPostgres ? "{$table}_{$columns[0]}_fkey" : "{$table}_ibfk_" . (count($schema['foreign']) + 1))] = ['foreign', [$columns[0], $other]];
        $schema['foreign'][] = ['column' => $columns[0], 'table' => $other, 'on' => $on[0], 'delete' => $delete];
    }

    private function column(string $table, string $name, ?string $collation = null): void
    {
        $start = $this->at;
        [$column, $isSerial] = $this->type($name, $collation);
        $column['shown'] = $this->show($start, $isSerial);
        $column += ['nullable' => !$isSerial, 'default' => null];
        $schema = &$this->database->schema[$table];
        $isNew = !isset($schema['columns'][$name]);
        $schema['columns'][$name] = $column;
        $constraint = null;
        while ($this->at < count($this->tokens) && !$this->is(',') && !$this->is(')')) {
            if ($this->accept('not', 'null')) {
                $column['nullable'] = false;
            } elseif ($this->accept('null')) {
                $column['nullable'] = true;
            } elseif ($this->accept('default')) {
                $column['shown']['isTextDefault'] = ($this->tokens[$this->at][0] ?? '') === 'string';
                $column['default'] = $this->default($name);
            } elseif ($this->accept('unsigned')) {
                $column['unsigned'] = true;
            } elseif ($this->accept('constraint')) {
                $constraint = $this->name();
            } elseif ($this->accept('primary', 'key') || ($this->is('key') && $this->accept('key'))) {
                $column['nullable'] = false;
                $this->addPrimary($table, [$name]);
            } elseif ($this->accept('unique')) {
                $this->accept('key') || $this->accept('index');
                $this->addIndex($table, 'unique', $constraint, [$name], true);
                $constraint = null;
            } elseif ($this->is('references')) {
                $this->references($table, [$name], $constraint);
                $constraint = null;
            } elseif ($this->accept('collate')) {
                $this->accept('=');
                $column['shown']['collation'] = (string) $this->tokens[$this->at][1];
                $column = $column['type'] === 'string' && Collation::isExact($this->tokens[$this->at][1]) ? ['isExact' => true] + $column : $column;
                $this->at++;
            } elseif ($this->accept('comment')) {
                $column['shown']['comment'] = (string) $this->tokens[$this->at++][1];
            } elseif ($this->accept('character', 'set') || $this->accept('charset') || $this->accept('after')) {
                $this->accept('=');
                $this->at++;
            } elseif ($this->accept('auto_increment') || $this->accept('autoincrement')) {
                $column['nullable'] = false;
                $column['shown']['extra'] = 'auto_increment';
            } elseif ($this->accept('on', 'update')) {
                $this->default($name);
                $this->notes[] = "{$table}.{$name} keeps its value when a statement changes the row: ON UPDATE CURRENT_TIMESTAMP is not modelled";
            } elseif ($this->accept('generated', 'by', 'default', 'as', 'identity') || $this->accept('generated', 'always', 'as', 'identity')) {
                $column['nullable'] = false;
                $this->is('(') && $this->group();
            } elseif ($this->accept('generated', 'always', 'as') || $this->accept('as')) {
                $this->group();
                $column['nullable'] = true;
                $this->notes[] = "The generated column {$table}.{$name} is not modelled: it is null";
            } elseif ($this->accept('check')) {
                $this->group();
                $this->notes[] = "The check of {$table}.{$name} is not modelled";
            } elseif (in_array(strtolower($this->tokens[$this->at][1]), self::IGNORED, true)) {
                $this->at++;
            } else {
                throw new NotModelled("`{$this->tokens[$this->at][1]}` in the column {$table}.{$name} is not modelled");
            }
        }
        $schema['columns'][$name] = $column;
        if ($isNew) {
            foreach ($this->database->state['tables'][$table] ?? [] as $key => $_) {
                $this->database->state['tables'][$table][$key][$name] = $column['default'] === ['now'] ? null : $column['default'] ?? ($column['nullable'] ? null : ColumnType::implicit($column));
            }
        }
    }

    /** @return array{name: string, type: string, extra?: string} how the type was written, for whoever asks the database */
    private function show(int $start, bool $isSerial): array
    {
        $text = '';
        for ($at = $start; $at < $this->at; $at++) {
            [$kind, $word] = $this->tokens[$at];
            $text .= $kind === 'string' ? "'{$word}'" : (preg_match('/\w$/', $text) === 1 && $kind === 'name' ? ' ' : '') . strtolower((string) $word);
        }
        $name = ['character varying' => 'varchar', 'double precision' => 'double', 'integer' => 'int', 'bool' => 'boolean', 'numeric' => 'decimal', 'dec' => 'decimal'];
        $text = (string) preg_replace_callback('/^(?:character varying|double precision|[a-z]+)\b/', static fn (array $match) => $name[$match[0]] ?? $match[0], $text);
        $text = $this->isPostgres ? $text : (string) preg_replace(['/^boolean$/', '/^((?:big|small|medium)?int|year)\(\d+\)/', '/^decimal\((\d+)\)$/', '/^decimal$/', '/^char$/', '/^bit$/'], ['tinyint(1)', '$1', 'decimal($1,0)', 'decimal(10,0)', 'char(1)', 'bit(1)'], $text);
        $text = $this->isPostgres && preg_match('/^(timestamp|time)(\(\d\))? with time zone$/', $text, $match) === 1 ? "{$match[1]}tz" . ($match[2] ?? '') : (string) preg_replace('/ with(out)? time zone$/', '', $text);
        return ['name' => (string) preg_replace('/\W.*$/s', '', $text), 'type' => $text] + ($isSerial && !$this->isPostgres ? ['extra' => 'auto_increment'] : []);
    }

    /** @return array{array<string, mixed>, bool} the column, and whether it numbers its rows */
    private function type(string $name, ?string $collation): array
    {
        $type = strtolower($this->name());
        if ($this->accept('.')) {
            $type = strtolower($this->name());
        }
        foreach ([['double', 'precision'], ['character', 'varying'], ['bit', 'varying']] as [$first, $second]) {
            if ($type === $first && $this->accept($second)) {
                $type = ['double' => 'double', 'character' => 'varchar', 'bit' => 'varbit'][$first];
            }
        }
        $sizes = $this->is('(') ? $this->arguments() : [];
        $this->accept('without', 'time', 'zone') || $this->accept('with', 'time', 'zone');
        if ($this->accept('[]') || ($this->accept('[') && $this->accept(']'))) {
            $this->notes[] = "The column {$name} is an array of PostgreSQL, which is modelled as a text";
            $type = 'longtext';
        }
        $isSerial = in_array($type, ['serial', 'bigserial', 'smallserial', 'serial4', 'serial8'], true);
        $kind = match (true) {
            in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8', 'boolean', 'bool', 'year', 'bit'], true) || $isSerial => 'int',
            in_array($type, ['decimal', 'numeric', 'dec', 'fixed', 'money'], true) => 'decimal',
            in_array($type, ['float', 'double', 'real', 'float4', 'float8'], true) => 'float',
            in_array($type, ['datetime', 'timestamp', 'timestamptz'], true) => 'datetime',
            $type === 'date' => 'date',
            default => 'string',
        };
        $column = ['type' => $kind, 'unsigned' => false, 'scale' => $kind === 'decimal' ? (int) ($sizes[1] ?? 0) : 0];
        $allowed = $type === 'enum' ? $sizes : $this->enums[$type] ?? null;
        if ($allowed !== null) {
            $column['allowed'] = $allowed;
        }
        $measured = ['int2' => 'smallint', 'int4' => 'int', 'int8' => 'bigint', 'serial' => 'int', 'serial4' => 'int', 'bigserial' => 'bigint', 'serial8' => 'bigint', 'smallserial' => 'smallint', 'character' => 'char', 'uuid' => 'char', 'year' => 'smallint', 'dec' => 'decimal', 'fixed' => 'decimal'][$type] ?? $type;
        // PostgreSQL has no limit but the one that is written.
        $isOpen = $this->isPostgres && ($type === 'text' || ($type === 'varchar' && $sizes === []));
        return [$column + ($isOpen ? [] : ColumnType::measure($measured, $type === 'uuid' ? 36 : ($sizes[0] ?? null), $kind === 'string' ? $collation : null)), $isSerial];
    }

    /** The value of DEFAULT: null for none, and ['now'] for the time of the statement. */
    private function default(string $name): mixed
    {
        $isGroup = $this->accept('(');
        [$kind, $text] = $this->tokens[$this->at] ?? ['', ''];
        $this->at++;
        $lower = strtolower($text);
        $value = match (true) {
            $kind === 'string' => $text,
            $kind === 'number' => str_contains($text, '.') ? $text : (int) $text,
            $text === '-' || $text === '+' => (int) ($text . $this->tokens[$this->at++][1]),
            $lower === 'true' => 1,
            $lower === 'false' => 0,
            $lower === 'null' => null,
            in_array($lower, ['current_timestamp', 'now', 'localtimestamp', 'localtime'], true) => ['now'],
            $lower === 'nextval' => null,
            default => false,
        };
        if (($lower === 'b' || $lower === 'x') && ($this->tokens[$this->at][0] ?? '') === 'string') {
            $value = $lower === 'b' ? (int) bindec($this->tokens[$this->at++][1]) : (int) hexdec($this->tokens[$this->at++][1]);
        }
        $this->is('(') && $this->group();
        while ($this->accept('::')) {
            $this->at++;
            $this->accept('.') && $this->at++;
            $this->accept('varying') || $this->accept('precision');
            $this->is('(') && $this->group();
            $this->accept('without', 'time', 'zone') || $this->accept('with', 'time', 'zone');
            $this->accept('[]');
        }
        if ($isGroup) {
            // Something may follow in it, which makes it an expression.
            for ($depth = 1; $depth > 0 && $this->at < count($this->tokens); $this->at++) {
                $depth += $this->is('(') ? 1 : ($this->is(')') ? -1 : 0);
                $value = $depth > 0 ? false : $value;
            }
        }
        if ($value === false) {
            $this->notes[] = "The default of the column {$name} is an expression ({$text}), which is not modelled: it has none";
            return null;
        }
        return $value;
    }

    /** @return array{list<string>, bool} the columns of a key, and whether it is of those columns and nothing else */
    private function indexed(): array
    {
        $this->expect('(');
        [$columns, $isPlain] = [[], true];
        do {
            if ($this->is('(') || ($this->tokens[$this->at + 1] ?? null) === ['symbol', '('] && ($this->tokens[$this->at + 2][0] ?? '') !== 'number') {
                $isPlain = false;
                $this->is('(') || $this->at++;
                $this->group();
            } else {
                $columns[] = $this->name();
                if ($this->is('(')) {
                    $isPlain = false; // the first characters of it only
                    $this->group();
                }
            }
            while (!$this->is(',') && !$this->is(')') && $this->at < count($this->tokens)) {
                $this->at++;
            }
        } while ($this->accept(','));
        $this->expect(')');
        return [$columns, $isPlain];
    }

    /** @return list<string> the values in parentheses */
    private function arguments(): array
    {
        $this->expect('(');
        $values = [];
        while (!$this->accept(')')) {
            if ($this->at >= count($this->tokens)) {
                throw new NotModelled('A parenthesis of this SQL is not closed');
            }
            $this->is(',') || $values[] = $this->tokens[$this->at][1];
            $this->at++;
        }
        return $values;
    }

    /** Leaves out what is in parentheses here. */
    private function group(): void
    {
        $this->expect('(');
        for ($depth = 1; $depth > 0; $this->at++) {
            if ($this->at >= count($this->tokens)) {
                throw new NotModelled('A parenthesis of this SQL is not closed');
            }
            $depth += $this->is('(') ? 1 : ($this->is(')') ? -1 : 0);
        }
    }

    /** Leaves out the rest of an action. */
    private function skip(): void
    {
        while ($this->at < count($this->tokens) && !$this->is(',')) {
            $this->is('(') ? $this->group() : $this->at++;
        }
    }

    private function table(): string
    {
        $name = $this->name();
        while ($this->accept('.')) {
            $name = $this->name();
        }
        return $name;
    }

    private function name(): string
    {
        $token = $this->tokens[$this->at++] ?? ['', 'the end'];
        if (!in_array($token[0], ['name', 'quoted'], true)) {
            throw new NotModelled("This SQL is not understood near `{$token[1]}`: a name was expected");
        }
        return $this->isPostgres && $token[0] === 'name' ? strtolower($token[1]) : $token[1];
    }

    private function is(string $text, int $ahead = 0): bool
    {
        $token = $this->tokens[$this->at + $ahead] ?? null;
        return $token !== null && $token[0] !== 'quoted' && $token[0] !== 'string' && strcasecmp($token[1], $text) === 0;
    }

    private function accept(string ...$texts): bool
    {
        foreach ($texts as $ahead => $text) {
            if (!$this->is($text, (int) $ahead)) {
                return false;
            }
        }
        $this->at += count($texts);
        return true;
    }

    private function expect(string $text): void
    {
        if (!$this->accept($text)) {
            throw new NotModelled("This SQL is not understood near `" . ($this->tokens[$this->at][1] ?? 'the end') . "`: `{$text}` was expected");
        }
    }

    private function read(string $sql): void
    {
        [$this->tokens, $this->at] = [[], 0];
        // What MySQL runs and others take for a comment.
        $sql = (string) preg_replace('~/\*!\d*(.*?)\*/~s', ' $1 ', $sql);
        $pattern = '~\s+|--[^\n]*|#[^\n]*|/\*.*?\*/|(?<string>\'(?:[^\'\\\\]|\'\'|\\\\.)*\')|(?<quoted>`(?:[^`]|``)+`|"(?:[^"]|"")*")|(?<number>\d+\.\d+|\d+)|(?<name>[A-Za-z_\x80-\xff][\w$\x80-\xff]*)|(?<symbol>::|\[\]|\$(\w*)\$.*?\$\6\$|.)~As';
        for ($at = 0; $at < strlen($sql); $at += strlen($match[0])) {
            if (preg_match($pattern, $sql, $match, 0, $at) !== 1) {
                throw new NotModelled('This SQL is not understood near `' . substr($sql, $at, 30) . '`');
            }
            foreach (['string', 'quoted', 'number', 'name', 'symbol'] as $kind) {
                if (($match[$kind] ?? '') !== '' && !($kind === 'symbol' && $match[0] === ';')) {
                    $this->tokens[] = [$kind, match (true) {
                        $kind === 'string' => $this->isPostgres ? str_replace("''", "'", substr($match[0], 1, -1)) : stripcslashes(str_replace("''", "'", substr($match[0], 1, -1))),
                        $kind === 'quoted' => str_replace($match[0][0] . $match[0][0], $match[0][0], substr($match[0], 1, -1)),
                        default => $match[0],
                    }];
                    break;
                }
            }
        }
    }
}
