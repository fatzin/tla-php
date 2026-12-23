<?php

// mysqli, on the model of the database that PDO has.

const MYSQLI_ASSOC = 1, MYSQLI_NUM = 2, MYSQLI_BOTH = 3, MYSQLI_STORE_RESULT = 0, MYSQLI_USE_RESULT = 1, MYSQLI_REPORT_OFF = 0, MYSQLI_REPORT_ERROR = 1, MYSQLI_REPORT_STRICT = 2, MYSQLI_REPORT_INDEX = 4, MYSQLI_REPORT_ALL = 255, MYSQLI_CLIENT_FOUND_ROWS = 2, MYSQLI_CLIENT_COMPRESS = 32, MYSQLI_CLIENT_SSL = 2048, MYSQLI_CLIENT_INTERACTIVE = 1024, MYSQLI_CLIENT_IGNORE_SPACE = 256, MYSQLI_OPT_CONNECT_TIMEOUT = 0, MYSQLI_OPT_LOCAL_INFILE = 8, MYSQLI_OPT_INT_AND_FLOAT_NATIVE = 201, MYSQLI_OPT_READ_TIMEOUT = 11, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT = 21, MYSQLI_INIT_COMMAND = 3, MYSQLI_SET_CHARSET_NAME = 7, MYSQLI_SET_CHARSET_DIR = 6, MYSQLI_READ_DEFAULT_FILE = 4, MYSQLI_READ_DEFAULT_GROUP = 5, MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT = 1, MYSQLI_TRANS_START_READ_WRITE = 2, MYSQLI_TRANS_START_READ_ONLY = 4, MYSQLI_TRANS_COR_AND_CHAIN = 1, MYSQLI_TRANS_COR_AND_NO_CHAIN = 2, MYSQLI_TRANS_COR_RELEASE = 4, MYSQLI_TRANS_COR_NO_RELEASE = 8, MYSQLI_NOT_NULL_FLAG = 1, MYSQLI_PRI_KEY_FLAG = 2, MYSQLI_UNIQUE_KEY_FLAG = 4, MYSQLI_AUTO_INCREMENT_FLAG = 512, MYSQLI_TYPE_LONG = 3, MYSQLI_TYPE_LONGLONG = 8, MYSQLI_TYPE_VAR_STRING = 253, MYSQLI_TYPE_STRING = 254, MYSQLI_TYPE_BLOB = 252, MYSQLI_TYPE_DATE = 10, MYSQLI_TYPE_DATETIME = 12, MYSQLI_TYPE_TIMESTAMP = 7, MYSQLI_TYPE_NEWDECIMAL = 246, MYSQLI_TYPE_DOUBLE = 5, MYSQLI_TYPE_FLOAT = 4, MYSQLI_TYPE_TINY = 1, MYSQLI_TYPE_SHORT = 2, MYSQLI_TYPE_INT24 = 9, MYSQLI_TYPE_JSON = 245, MYSQLI_STMT_ATTR_CURSOR_TYPE = 1, MYSQLI_STMT_ATTR_UPDATE_MAX_LENGTH = 0, MYSQLI_CURSOR_TYPE_NO_CURSOR = 0, MYSQLI_CURSOR_TYPE_READ_ONLY = 1;

class mysqli_sql_exception extends RuntimeException
{
    protected string $sqlstate = '00000';
    public function getSqlState(): string { return $this->sqlstate; }
}

class mysqli_driver
{
    public string $client_info = '';
    public int $client_version = 0;
    public int $driver_version = 101009;
    public bool $reconnect = false;
    public int $report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
}

class mysqli
{
    const IS_SHARED = true;
    private static int $report_ = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
    private ?PDO $pdo_ = null;
    private int $errno_ = 0;
    private string $error_ = '';
    private string $state_ = '00000';
    private int|string $affected_ = 0;
    private bool $isAuto_ = true;
    private bool $isOpen_ = false;
    private bool $isNative_ = false;
    private string $database_ = '';
    /** @var list<mysqli_result|bool> */
    private array $results_ = [];

    public function __construct(?string $hostname = null, ?string $username = null, ?string $password = null, ?string $database = null, ?int $port = null, ?string $socket = null)
    {
        if (\TlaPhp\Php\Db::isPostgres()) {
            \TlaPhp\unsupported('mysqli is for MySQL, and the scenario runs on PostgreSQL: use --database mysql');
        }
        if (func_num_args() > 0) {
            $this->real_connect($hostname, $username, $password, $database);
        }
    }
    public static function report_(int $flags): void { self::$report_ = $flags; }
    public function init(): void {}
    public function connect(?string $hostname = null, ?string $username = null, ?string $password = null, ?string $database = null, ?int $port = null, ?string $socket = null): bool { return $this->real_connect($hostname, $username, $password, $database); }
    public function real_connect(?string $hostname = null, ?string $username = null, ?string $password = null, ?string $database = null, ?int $port = null, ?string $socket = null, int $flags = 0): bool
    {
        $this->database_ = $database ?? 'app';
        $this->pdo_ = new PDO("mysql:host=localhost;dbname={$this->database_}", null, null, ($flags & MYSQLI_CLIENT_FOUND_ROWS) !== 0 ? [PDO::MYSQL_ATTR_FOUND_ROWS => true] : []);
        return true;
    }
    public function __get(string $name): mixed
    {
        return match ($name) {
            'affected_rows' => $this->affected_,
            'insert_id' => (int) $this->need_()->lastInsertId(),
            'errno' => $this->errno_,
            'error' => $this->error_,
            'error_list' => $this->errno_ === 0 ? [] : [['errno' => $this->errno_, 'sqlstate' => $this->state_, 'error' => $this->error_]],
            'sqlstate' => $this->state_,
            'connect_errno' => 0,
            'connect_error' => null,
            'server_info' => '8.4.13',
            'server_version' => 80413,
            'client_info' => 'mysqlnd ' . PHP_VERSION,
            'client_version' => PHP_VERSION_ID,
            'host_info' => 'localhost via TCP/IP',
            'protocol_version' => 10,
            'thread_id' => 1,
            'warning_count' => 0,
            'info' => null,
            'field_count' => ($this->results_[0] ?? null) instanceof mysqli_result ? $this->results_[0]->field_count : 0,
            default => \TlaPhp\unsupported("mysqli::\${$name} is not modelled"),
        };
    }
    public function __isset(string $name): bool { return in_array($name, ['affected_rows', 'insert_id', 'errno', 'error', 'sqlstate', 'connect_errno', 'server_info', 'server_version', 'client_info', 'host_info', 'thread_id'], true); }
    private function need_(): PDO { return $this->pdo_ ?? throw new Error('mysqli object is not fully initialized'); }

    /** @return array{rows: ?list<array<string, mixed>>, columns: list<string>, count: int}|false */
    public function run_(string $sql, array $parameters = [], ?array &$failure = null): array|false
    {
        $pdo = $this->need_();
        [$this->errno_, $this->error_, $this->state_, $failure] = [0, '', '00000', null];
        $word = strtoupper(preg_match('/^\s*(?:\/\*.*?\*\/\s*)*(\w+)/s', $sql, $match) === 1 ? $match[1] : '');
        try {
            if (!$this->isAuto_ && !$this->isOpen_ && !in_array($word, ['BEGIN', 'START', 'COMMIT', 'ROLLBACK', 'SET', 'USE'], true)) {
                $pdo->run('BEGIN', []);
                $this->isOpen_ = true;
            }
            $result = $pdo->run($sql, $parameters);
        } catch (PDOException $exception) {
            $failure = [$exception->errorInfo[1] ?? 0, $exception->errorInfo[2] ?? $exception->getMessage(), $exception->errorInfo[0] ?? 'HY000'];
            [$this->errno_, $this->error_, $this->state_] = $failure;
            $this->affected_ = -1;
            $this->isOpen_ = $this->isOpen_ && $this->errno_ !== 1213;
            return $this->fail_($failure);
        }
        $this->isOpen_ = match ($word) {
            'BEGIN', 'START' => true,
            'COMMIT', 'ROLLBACK' => $this->isOpen_ && preg_match('/^\s*rollback\s+(work\s+)?to\b/i', $sql) === 1,
            default => $this->isOpen_,
        };
        $this->affected_ = is_array($result) ? count($result) : (int) $result;
        return ['rows' => is_array($result) ? $result : null, 'columns' => is_array($result) ? $pdo->columnsOf_($sql, $parameters) : [], 'count' => $this->affected_];
    }
    /** @param array{int, string, string} $failure */
    public function fail_(array $failure): false
    {
        if ((self::$report_ & MYSQLI_REPORT_ERROR) === 0) {
            return false;
        }
        if ((self::$report_ & MYSQLI_REPORT_STRICT) === 0) {
            trigger_error("mysqli::query(): ({$failure[2]}/{$failure[0]}): {$failure[1]}", E_USER_WARNING);
            return false;
        }
        $exception = new mysqli_sql_exception($failure[1], $failure[0]);
        \TlaPhp\write_property($exception, 'sqlstate', $failure[2]);
        throw $exception;
    }
    public function isNative_(): bool { return $this->isNative_; }
    public function isAuto_(): bool { return $this->isAuto_; }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $result = $this->run_($query);
        return $result === false ? false : $this->give_($result, !$this->isNative_);
    }
    /** @param array{rows: ?list<array<string, mixed>>, columns: list<string>, count: int} $result */
    public function give_(array $result, bool $isText): mysqli_result|bool
    {
        if ($result['rows'] === null) {
            return true;
        }
        return new mysqli_result($isText ? array_map(fn (array $row) => array_map(fn ($value) => $value === null ? null : (string) $value, $row), $result['rows']) : $result['rows'], $result['columns']);
    }
    public function real_query(string $query): bool
    {
        $result = $this->query($query);
        $this->results_ = $result === false ? [] : [$result];
        return $result !== false;
    }
    public function multi_query(string $query): bool
    {
        $this->results_ = [];
        foreach (\TlaPhp\statements_of($query) as $one) {
            $result = $this->query($one);
            if ($result === false) {
                return $this->results_ !== [];
            }
            $this->results_[] = $result;
        }
        return true;
    }
    public function more_results(): bool { return count($this->results_) > 1; }
    public function next_result(): bool { array_shift($this->results_); return $this->results_ !== []; }
    public function store_result(int $mode = 0): mysqli_result|false { return ($this->results_[0] ?? false) instanceof mysqli_result ? $this->results_[0] : false; }
    public function use_result(): mysqli_result|false { return $this->store_result(); }
    public function prepare(string $query): mysqli_stmt|false
    {
        $this->need_();
        try {
            return new mysqli_stmt($this, $query);
        } catch (\TlaPhp\Php\DatabaseError $error) {
            [$this->errno_, $this->error_, $this->state_] = [$error->errno, $error->text, $error->sqlState];
            return $this->fail_([$error->errno, $error->text, $error->sqlState]);
        }
    }
    public function execute_query(string $query, ?array $params = null): mysqli_result|bool
    {
        $statement = $this->prepare($query);
        if ($statement === false || !$statement->execute($params)) {
            return false;
        }
        return $statement->get_result() ?: true;
    }
    public function begin_transaction(int $flags = 0, ?string $name = null): bool { return $this->run_('BEGIN') !== false; }
    public function commit(int $flags = 0, ?string $name = null): bool { return $this->run_('COMMIT') !== false; }
    public function rollback(int $flags = 0, ?string $name = null): bool { return $this->run_('ROLLBACK') !== false; }
    public function savepoint(string $name): bool { return $this->run_("SAVEPOINT `{$name}`") !== false; }
    public function release_savepoint(string $name): bool { return $this->run_("RELEASE SAVEPOINT `{$name}`") !== false; }
    public function autocommit(bool $enable): bool
    {
        if ($enable && $this->isOpen_) {
            $this->run_('COMMIT');
        }
        $this->isAuto_ = $enable;
        return true;
    }
    public function real_escape_string(string $string): string { return substr(\TlaPhp\Php\Db::quote($string), 1, -1); }
    public function escape_string(string $string): string { return $this->real_escape_string($string); }
    public function set_charset(string $charset): bool { return true; }
    public function character_set_name(): string { return 'utf8mb4'; }
    public function select_db(string $database): bool { $this->database_ = $database; return true; }
    public function options(int $option, mixed $value): bool
    {
        if ($option === MYSQLI_OPT_INT_AND_FLOAT_NATIVE) {
            $this->isNative_ = (bool) $value;
        }
        return true;
    }
    public function set_opt(int $option, mixed $value): bool { return $this->options($option, $value); }
    public function ssl_set(?string $key, ?string $certificate, ?string $ca_certificate, ?string $ca_path, ?string $cipher_algos): true { return true; }
    public function ping(): bool { return true; }
    public function stat(): string|false { return 'Uptime: 1'; }
    public function get_server_info(): string { return '8.4.13'; }
    public function close(): true
    {
        if ($this->isOpen_) {
            $this->run_('ROLLBACK');
        }
        $this->pdo_ = null;
        return true;
    }
}

class mysqli_result implements IteratorAggregate
{
    public int $current_field = 0;
    public int $field_count;
    public ?array $lengths = null;
    public int|string $num_rows;
    public int $type = 0;
    private int $at_ = 0;
    /** @param list<array<string, mixed>> $rows_ @param list<string> $columns_ */
    public function __construct(private mixed $rows_, private array $columns_)
    {
        $this->field_count = count($columns_);
        $this->num_rows = count($rows_);
    }
    public function getIterator(): Iterator
    {
        $this->at_ = 0;
        while (($row = $this->fetch_assoc()) !== null) {
            yield $row;
        }
    }
    public function fetch_assoc(): array|null|false { return $this->rows_[$this->at_++] ?? null; }
    public function fetch_row(): array|null|false { return $this->fetch_array(MYSQLI_NUM); }
    public function fetch_array(int $mode = MYSQLI_BOTH): array|null|false
    {
        $row = $this->fetch_assoc();
        return $row === null || $mode === MYSQLI_ASSOC ? $row : ($mode === MYSQLI_NUM ? array_values($row) : self::both_($row));
    }
    private static function both_(array $row): array
    {
        $both = [];
        foreach (array_keys($row) as $index => $name) {
            $both[$index] = $row[$name];
            $both[$name] = $row[$name];
        }
        return $both;
    }
    public function fetch_object(string $class = 'stdClass', array $constructor_args = []): object|null|false
    {
        $row = $this->fetch_assoc();
        if ($row === null) {
            return null;
        }
        if ($class === 'stdClass') {
            return (object) $row;
        }
        $object = \TlaPhp\construct($class, null);
        foreach ($row as $name => $value) {
            \TlaPhp\write_property($object, $name, $value);
        }
        if (method_exists($object, '__construct')) {
            $object->__construct(...$constructor_args);
        }
        return $object;
    }
    public function fetch_column(int $column = 0): null|int|float|string|false { $row = $this->fetch_assoc(); return $row === null ? false : array_values($row)[$column]; }
    public function fetch_all(int $mode = MYSQLI_NUM): array
    {
        $rows = [];
        while (($row = $this->fetch_array($mode)) !== null) {
            $rows[] = $row;
        }
        return $rows;
    }
    public function data_seek(int $offset): bool { $this->at_ = $offset; return $offset < $this->num_rows; }
    public function fetch_fields(): array { return array_map(fn (string $name) => (object) ['name' => $name, 'orgname' => $name, 'table' => '', 'orgtable' => '', 'def' => '', 'db' => '', 'catalog' => 'def', 'max_length' => 0, 'length' => 0, 'charsetnr' => 0, 'flags' => 0, 'type' => 253, 'decimals' => 0], $this->columns_); }
    public function fetch_field(): object|false { return $this->fetch_fields()[$this->current_field++] ?? false; }
    public function fetch_field_direct(int $index): object|false { return $this->fetch_fields()[$index] ?? false; }
    public function free(): void { $this->rows_ = []; }
    public function close(): void { $this->rows_ = []; }
    public function free_result(): void { $this->rows_ = []; }
}

class mysqli_stmt
{
    public int|string $affected_rows = 0;
    public int|string $insert_id = 0;
    public int|string $num_rows = 0;
    public int $param_count = 0;
    public int $field_count = 0;
    public int $errno = 0;
    public string $error = '';
    public array $error_list = [];
    public string $sqlstate = '00000';
    public int $id = 1;
    private string $types_ = '';
    private array $bound_ = [];
    private array $into_ = [];
    private ?mysqli_result $result_ = null;

    public function __construct(private mysqli $link_, private ?string $query_ = null)
    {
        if ($query_ !== null) {
            $this->prepare($query_);
        }
    }
    public function prepare(string $query): bool
    {
        $this->query_ = $query;
        $this->param_count = count(\TlaPhp\placeholders($query));
        if (!\TlaPhp\is_ddl($query) && !\TlaPhp\is_catalog($query)) {
            \TlaPhp\op('names', 'sql', $query, array_fill(0, $this->param_count, null));
        }
        return true;
    }
    public function bind_param(string $types, mixed &...$vars): bool
    {
        if (strlen($types) !== count($vars)) {
            throw new ArgumentCountError('The number of elements in the type definition string must match the number of bind variables');
        }
        if (count($vars) !== $this->param_count) {
            throw new ArgumentCountError('The number of variables must match the number of parameters in the prepared statement');
        }
        $this->types_ = $types;
        $this->bound_ = [];
        foreach ($vars as $index => &$var) {
            $this->bound_[$index] = &$var;
        }
        return true;
    }
    public function execute(?array $params = null): bool
    {
        if ($params !== null && !array_is_list($params)) {
            throw new ValueError('mysqli_stmt::execute(): Argument #1 ($params) must be a list array');
        }
        if (count($params ?? $this->bound_) !== $this->param_count) {
            throw $params === null ? new mysqli_sql_exception('No data supplied for parameters in prepared statement', 2031) : new ValueError("mysqli_stmt::execute(): Argument #1 (\$params) must consist of exactly {$this->param_count} elements, " . count($params) . ' present');
        }
        $sent = [];
        foreach ($params ?? $this->bound_ as $index => $value) {
            $sent[$index] = $value === null ? null : match ($params === null ? $this->types_[$index] : 's') {
                'i' => (int) $value,
                'd' => (float) $value,
                default => (string) $value,
            };
        }
        $result = $this->link_->run_($this->query_, $sent, $failure);
        [$this->errno, $this->error, $this->sqlstate] = $failure ?? [0, '', '00000'];
        $this->affected_rows = $this->link_->affected_rows;
        if ($result === false) {
            return false;
        }
        $this->insert_id = $this->link_->insert_id;
        $this->field_count = count($result['columns']);
        $this->result_ = $result['rows'] === null ? null : $this->link_->give_($result, false);
        return true;
    }
    public function get_result(): mysqli_result|false { $result = $this->result_; $this->result_ = null; return $result ?? false; }
    public function store_result(): bool { $this->num_rows = $this->result_->num_rows ?? 0; return true; }
    public function result_metadata(): mysqli_result|false { return $this->result_ ?? false; }
    public function bind_result(mixed &...$vars): bool
    {
        $this->into_ = [];
        foreach ($vars as $index => &$var) {
            $this->into_[$index] = &$var;
        }
        return true;
    }
    public function fetch(): ?bool
    {
        $row = $this->result_?->fetch_row();
        if ($row === null) {
            return null;
        }
        foreach ($row as $index => $value) {
            $this->into_[$index] = $value;
        }
        return true;
    }
    public function data_seek(int $offset): void { $this->result_?->data_seek($offset); }
    public function free_result(): void { $this->result_ = null; }
    public function reset(): bool { $this->result_ = null; return true; }
    public function close(): true { $this->result_ = null; return true; }
    public function attr_set(int $attribute, int $value): bool { return true; }
    public function more_results(): bool { return false; }
    public function next_result(): bool { return false; }
}

function mysqli_report(int $flags): bool { mysqli::report_($flags); return true; }
function mysqli_init(): mysqli|false { return new mysqli(); }
function mysqli_connect(?string $hostname = null, ?string $username = null, ?string $password = null, ?string $database = null, ?int $port = null, ?string $socket = null): mysqli|false { return new mysqli($hostname, $username, $password, $database, $port, $socket); }
function mysqli_real_connect(mysqli $mysql, ?string $hostname = null, ?string $username = null, ?string $password = null, ?string $database = null, ?int $port = null, ?string $socket = null, int $flags = 0): bool { return $mysql->real_connect($hostname, $username, $password, $database, $port, $socket, $flags); }
function mysqli_connect_errno(): int { return 0; }
function mysqli_connect_error(): ?string { return null; }
function mysqli_query(mysqli $mysql, string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool { return $mysql->query($query, $result_mode); }
function mysqli_real_query(mysqli $mysql, string $query): bool { return $mysql->real_query($query); }
function mysqli_multi_query(mysqli $mysql, string $query): bool { return $mysql->multi_query($query); }
function mysqli_more_results(mysqli $mysql): bool { return $mysql->more_results(); }
function mysqli_next_result(mysqli $mysql): bool { return $mysql->next_result(); }
function mysqli_store_result(mysqli $mysql, int $mode = 0): mysqli_result|false { return $mysql->store_result(); }
function mysqli_use_result(mysqli $mysql): mysqli_result|false { return $mysql->store_result(); }
function mysqli_execute_query(mysqli $mysql, string $query, ?array $params = null): mysqli_result|bool { return $mysql->execute_query($query, $params); }
function mysqli_prepare(mysqli $mysql, string $query): mysqli_stmt|false { return $mysql->prepare($query); }
function mysqli_begin_transaction(mysqli $mysql, int $flags = 0, ?string $name = null): bool { return $mysql->begin_transaction($flags, $name); }
function mysqli_commit(mysqli $mysql, int $flags = 0, ?string $name = null): bool { return $mysql->commit($flags, $name); }
function mysqli_rollback(mysqli $mysql, int $flags = 0, ?string $name = null): bool { return $mysql->rollback($flags, $name); }
function mysqli_savepoint(mysqli $mysql, string $name): bool { return $mysql->savepoint($name); }
function mysqli_autocommit(mysqli $mysql, bool $enable): bool { return $mysql->autocommit($enable); }
function mysqli_affected_rows(mysqli $mysql): int|string { return $mysql->affected_rows; }
function mysqli_insert_id(mysqli $mysql): int|string { return $mysql->insert_id; }
function mysqli_errno(mysqli $mysql): int { return $mysql->errno; }
function mysqli_error(mysqli $mysql): string { return $mysql->error; }
function mysqli_error_list(mysqli $mysql): array { return $mysql->error_list; }
function mysqli_sqlstate(mysqli $mysql): string { return $mysql->sqlstate; }
function mysqli_real_escape_string(mysqli $mysql, string $string): string { return $mysql->real_escape_string($string); }
function mysqli_escape_string(mysqli $mysql, string $string): string { return $mysql->real_escape_string($string); }
function mysqli_set_charset(mysqli $mysql, string $charset): bool { return $mysql->set_charset($charset); }
function mysqli_character_set_name(mysqli $mysql): string { return $mysql->character_set_name(); }
function mysqli_select_db(mysqli $mysql, string $database): bool { return $mysql->select_db($database); }
function mysqli_options(mysqli $mysql, int $option, mixed $value): bool { return $mysql->options($option, $value); }
function mysqli_ping(mysqli $mysql): bool { return true; }
function mysqli_get_server_info(mysqli $mysql): string { return $mysql->server_info; }
function mysqli_get_server_version(mysqli $mysql): int { return $mysql->server_version; }
function mysqli_get_client_info(?mysqli $mysql = null): string { return 'mysqlnd ' . PHP_VERSION; }
function mysqli_thread_id(mysqli $mysql): int { return 1; }
function mysqli_close(mysqli $mysql): true { return $mysql->close(); }
function mysqli_fetch_assoc(mysqli_result $result): array|null|false { return $result->fetch_assoc(); }
function mysqli_fetch_row(mysqli_result $result): array|null|false { return $result->fetch_row(); }
function mysqli_fetch_array(mysqli_result $result, int $mode = MYSQLI_BOTH): array|null|false { return $result->fetch_array($mode); }
function mysqli_fetch_object(mysqli_result $result, string $class = 'stdClass', array $constructor_args = []): object|null|false { return $result->fetch_object($class, $constructor_args); }
function mysqli_fetch_column(mysqli_result $result, int $column = 0): null|int|float|string|false { return $result->fetch_column($column); }
function mysqli_fetch_all(mysqli_result $result, int $mode = MYSQLI_NUM): array { return $result->fetch_all($mode); }
function mysqli_fetch_fields(mysqli_result $result): array { return $result->fetch_fields(); }
function mysqli_num_rows(mysqli_result $result): int|string { return $result->num_rows; }
function mysqli_num_fields(mysqli_result $result): int { return $result->field_count; }
function mysqli_data_seek(mysqli_result $result, int $offset): bool { return $result->data_seek($offset); }
function mysqli_free_result(mysqli_result $result): void { $result->free(); }
function mysqli_stmt_init(mysqli $mysql): mysqli_stmt { return new mysqli_stmt($mysql); }
function mysqli_stmt_prepare(mysqli_stmt $statement, string $query): bool { return $statement->prepare($query); }
function mysqli_stmt_bind_param(mysqli_stmt $statement, string $types, mixed &...$vars): bool { return $statement->bind_param($types, ...$vars); }
function mysqli_stmt_execute(mysqli_stmt $statement, ?array $params = null): bool { return $statement->execute($params); }
function mysqli_stmt_get_result(mysqli_stmt $statement): mysqli_result|false { return $statement->get_result(); }
function mysqli_stmt_bind_result(mysqli_stmt $statement, mixed &...$vars): bool { return $statement->bind_result(...$vars); }
function mysqli_stmt_fetch(mysqli_stmt $statement): ?bool { return $statement->fetch(); }
function mysqli_stmt_store_result(mysqli_stmt $statement): bool { return $statement->store_result(); }
function mysqli_stmt_num_rows(mysqli_stmt $statement): int|string { return $statement->num_rows; }
function mysqli_stmt_affected_rows(mysqli_stmt $statement): int|string { return $statement->affected_rows; }
function mysqli_stmt_insert_id(mysqli_stmt $statement): int|string { return $statement->insert_id; }
function mysqli_stmt_errno(mysqli_stmt $statement): int { return $statement->errno; }
function mysqli_stmt_error(mysqli_stmt $statement): string { return $statement->error; }
function mysqli_stmt_free_result(mysqli_stmt $statement): void { $statement->free_result(); }
function mysqli_stmt_close(mysqli_stmt $statement): true { return $statement->close(); }
