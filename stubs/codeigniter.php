<?php

declare(strict_types=1);

// CodeIgniter 4, as the interpreter of `tla php` runs it. It answers as the
// framework does, and parts follow its code: see THIRD-PARTY.md. What is not here is an error, never ignored.
// This file is read, never executed.

namespace {
function model(string $name, bool $getShared = true, $conn = null): ?object { return \CodeIgniter\ModelledApplication::shared(class_exists($name) ? $name : "App\\Models\\{$name}"); }
function db_connect($db = null, bool $getShared = true): \CodeIgniter\Database\BaseConnection
{
    if ($db instanceof \CodeIgniter\Database\BaseConnection) {
        return $db;
    }
    if (is_string($db) && $db !== 'default') {
        \TlaPhp\unsupported("db_connect('{$db}'): only the default group is modelled");
    }
    // Only DBDebug is read from a configuration given by hand; the connection is the one of the process.
    return is_array($db) && ($db['DBDebug'] ?? true) === false ? new \CodeIgniter\Database\BaseConnection(false) : \CodeIgniter\ModelledApplication::shared(\CodeIgniter\Database\BaseConnection::class);
}
function service(string $name, ...$params): ?object { return \CodeIgniter\Config\BaseService::find_($name, $params); }
function single_service(string $name, ...$params): ?object { return service($name, ...$params); }
function cache(?string $key = null): mixed { $cache = service('cache'); return $key === null ? $cache : $cache->get($key); }
function log_message(string $level, string $message, array $context = []): void {}
function helper(array|string $filenames): void { foreach ((array) $filenames as $name) { if (!in_array($name, ['form', 'url', 'text', 'date', 'array', 'html', 'number', 'inflector'], true)) { \TlaPhp\unsupported("helper('{$name}') is not modelled"); } } }
function config(string $name, bool $getShared = true): ?object { return \CodeIgniter\ModelledApplication::shared(class_exists($name) ? $name : "Config\\{$name}"); }
function esc($data, string $context = 'html', ?string $encoding = null)
{
    if (is_array($data)) {
        return array_map(fn ($value) => esc($value, $context, $encoding), $data);
    }
    if (is_string($data)) {
        return match (strtolower($context)) { 'raw' => $data, 'html' => htmlspecialchars($data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), default => \TlaPhp\unsupported("esc() in the context {$context} is not modelled") };
    }
    return $data;
}
function request(): \CodeIgniter\HTTP\IncomingRequest { return service('request'); }
function response(): \CodeIgniter\HTTP\Response { return service('response'); }
}

namespace CodeIgniter {

class ModelledApplication
{
    public static function shared(string $class): object
    {
        $container = \TlaPhp\Php\Container::get();
        $object = $container->make($class);
        $container->instance($class, $object);
        return $object;
    }
    public static function migrate(): void
    {
        foreach (\TlaPhp\migrations('app/Database/Migrations') as $migration) {
            $problem = \TlaPhp\attempt(fn () => $migration->up(), true);
            if ($problem !== null) {
                \TlaPhp\note("WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: {$problem}");
            }
        }
    }
}

/** The model of CodeIgniter 4, with the query builder's methods on it. */
abstract class Model
{
    const NOT_MODELLED = ['chunk', 'paginate', 'insertBatch', 'updateBatch', 'replace', 'purgeDeleted', 'setValidationRule', 'setValidationRules'];
    protected $db;
    protected $table;
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [];
    protected $useTimestamps = false;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';
    protected $validationRules = [];
    protected $validationMessages = [];
    protected $skipValidation = false;
    protected $cleanValidationRules = true;
    protected $allowEmptyInserts = false;
    protected $updateOnlyChanged = true;
    protected $DBGroup;
    protected array $casts = [];
    protected $allowCallbacks = true;
    protected $beforeInsert = [];
    protected $afterInsert = [];
    protected $beforeUpdate = [];
    protected $afterUpdate = [];
    protected $beforeFind = [];
    protected $afterFind = [];
    protected $beforeDelete = [];
    protected $afterDelete = [];
    private ?Database\BaseBuilder $builder_ = null;
    private ?bool $deleted_ = null;
    private ?string $as_ = null;
    private $insertId_ = 0;
    private array $tempData_ = [];
    private bool $callbacks_ = true;
    private ?Validation\Validation $validation_ = null;

    public function __construct($db = null, $validation = null)
    {
        $this->db = $db ?? db_connect();
        $this->callbacks_ = $this->allowCallbacks;
        $this->initialize();
    }
    protected function initialize() {}

    public function builder(?string $table = null): Database\BaseBuilder
    {
        if ($table !== null && $table !== $this->table) {
            return $this->db->table($table);
        }
        return $this->builder_ ??= $this->db->table($this->table);
    }
    public function db() { return $this->db; }
    public function getInsertID() { return $this->insertId_; }
    public function affectedRows() { return $this->db->affectedRows(); }
    public function errors(bool $forceDB = false): array
    {
        if ($this->validation_ !== null && !$forceDB && !$this->skipValidation && ($errors = $this->validation_->getErrors()) !== []) {
            return $errors;
        }
        $error = $this->db->error();
        return (int) $error['code'] === 0 ? [] : [Database\MySQLi\Connection::class => $error['message']];
    }
    public function getValidationRules(array $options = []): array
    {
        if (is_string($this->validationRules)) {
            \TlaPhp\unsupported('A group of validation rules by name is not modelled');
        }
        $rules = $this->validationRules;
        if (isset($options['except'])) {
            return array_diff_key($rules, array_flip($options['except']));
        }
        return isset($options['only']) ? array_intersect_key($rules, array_flip($options['only'])) : $rules;
    }
    public function getValidationMessages(): array { return $this->validationMessages; }
    public function setValidationMessages(array $validationMessages): static { $this->validationMessages = $validationMessages; return $this; }
    public function cleanRules(bool $choice = false): static { $this->cleanValidationRules = $choice; return $this; }
    public function validate($row): bool
    {
        if ($this->skipValidation) {
            return true;
        }
        $rules = $this->getValidationRules();
        if ($rules === []) {
            return true;
        }
        if (is_object($row)) {
            \TlaPhp\unsupported('validate() of an object is not modelled: give an array');
        }
        if ($row === []) {
            return true;
        }
        if ($this->cleanValidationRules) {
            $rules = array_intersect_key($rules, $row);
        }
        if ($rules === []) {
            return true;
        }
        $this->validation_ ??= new Validation\Validation();
        return $this->validation_->reset()->setRules($rules, $this->validationMessages)->run($row);
    }
    public function asArray(): static { $this->as_ = 'array'; return $this; }
    public function asObject(string $class = 'object'): static { $this->as_ = $class; return $this; }
    public function withDeleted(bool $val = true): static { $this->deleted_ = $val ? null : false; $this->useSoftDeletes_ = !$val; return $this; }
    public function onlyDeleted(): static { $this->useSoftDeletes_ = false; $this->builder()->where("{$this->table}.{$this->deletedField} IS NOT NULL"); return $this; }
    private ?bool $useSoftDeletes_ = null;
    public function skipValidation(bool $skip = true): static { $this->skipValidation = $skip; return $this; }
    public function protect(bool $protect = true): static { $this->protectFields = $protect; return $this; }
    public function allowCallbacks(bool $val = true): static { $this->callbacks_ = $val; return $this; }
    /** Kept until insert() or update(), which validate it, protect its fields and add the timestamps. */
    public function set($key, $value = '', ?bool $escape = null): static
    {
        $data = is_array($key) ? $key : (is_object($key) ? get_object_vars($key) : [$key => $value]);
        foreach (array_keys($data) as $name) {
            $this->tempData_['escape'][$name] = $escape;
        }
        $this->tempData_['data'] = [...($this->tempData_['data'] ?? []), ...$data];
        return $this;
    }

    private function tell(string $event, array $data): array
    {
        if ($this->callbacks_) {
            foreach ($this->{$event} as $method) {
                if (!method_exists($this, $method)) {
                    throw Database\Exceptions\DataException::forInvalidMethodTriggered($method);
                }
                $data = $this->{$method}($data);
            }
        }
        return $data;
    }
    private function finish(): void { $this->builder_ = null; $this->useSoftDeletes_ = null; $this->as_ = null; $this->callbacks_ = $this->allowCallbacks; }
    private function live(): void
    {
        if ($this->useSoftDeletes_ ?? $this->useSoftDeletes) {
            $this->builder()->where("{$this->table}.{$this->deletedField}", null);
        }
    }
    private function shape(?array $row): array|object|null
    {
        if ($row === null) {
            return null;
        }
        foreach ($this->casts as $field => $type) {
            if (array_key_exists($field, $row)) {
                $row[$field] = Entity\Entity::cast_($row[$field], $type);
            }
        }
        $as = $this->as_ ?? $this->returnType;
        if ($as === 'array') {
            return $row;
        }
        if ($as === 'object') {
            return (object) $row;
        }
        $object = new $as();
        if ($object instanceof Entity\Entity) {
            return $object->injectRawData($row);
        }
        foreach ($row as $name => $value) {
            $object->{$name} = $value;
        }
        return $object;
    }

    public function find($id = null)
    {
        $data = $this->tell('beforeFind', ['id' => $id, 'method' => 'find', 'singleton' => is_numeric($id) || is_string($id)]);
        if (isset($data['returnData'])) {
            return $data['data'];
        }
        $this->live();
        $isOne = is_numeric($id) || is_string($id);
        $builder = $this->builder();
        if ($isOne) {
            $builder->where("{$this->table}.{$this->primaryKey}", $id);
        } elseif (is_array($id)) {
            $builder->whereIn("{$this->table}.{$this->primaryKey}", $id);
        }
        $rows = array_map($this->shape(...), $builder->get()->getResultArray());
        $this->finish();
        return $this->tell('afterFind', ['id' => $id, 'data' => $isOne ? ($rows[0] ?? null) : $rows, 'method' => 'find', 'singleton' => $isOne])['data'];
    }
    public function findAll(?int $limit = null, int $offset = 0)
    {
        if (Database\BaseBuilder::zeroIsAll_()) {
            $limit ??= 0;
        }
        $this->tell('beforeFind', ['method' => 'findAll', 'limit' => $limit, 'offset' => $offset, 'singleton' => false]);
        $this->live();
        $rows = array_map($this->shape(...), $this->builder()->get($limit, $offset)->getResultArray());
        $this->finish();
        return $this->tell('afterFind', ['data' => $rows, 'limit' => $limit, 'offset' => $offset, 'method' => 'findAll', 'singleton' => false])['data'];
    }
    public function first()
    {
        $this->tell('beforeFind', ['method' => 'first', 'singleton' => true]);
        $this->live();
        $builder = $this->builder();
        if (!$builder->isOrdered_()) {
            $builder->orderBy("{$this->table}.{$this->primaryKey}", 'asc');
        }
        $row = $this->shape($builder->get(1)->getRowArray());
        $this->finish();
        return $this->tell('afterFind', ['data' => $row, 'method' => 'first', 'singleton' => true])['data'];
    }
    public function findColumn(string $columnName) { $this->live(); $rows = $this->builder()->select($columnName)->get()->getResultArray(); $this->finish(); return array_column($rows, $columnName); }
    public function countAllResults(bool $reset = true, bool $test = false) { $this->live(); $count = $this->builder()->countAllResults($reset); if ($reset) { $this->finish(); } return $count; }

    private function now(): int|string { $now = new \DateTimeImmutable('now'); return match ($this->dateFormat) { 'int' => $now->getTimestamp(), 'date' => $now->format('Y-m-d'), 'datetime' => $now->format('Y-m-d H:i:s') }; }
    /** BaseModel::transformDataToArray(): what is empty is refused before anything is validated. */
    private function transform_($row, string $type): array
    {
        if (!$this->allowEmptyInserts && ($row === null || $row === [])) {
            throw Database\Exceptions\DataException::forEmptyDataset($type);
        }
        $onlyChanged = $this->skipValidation === false && $this->cleanValidationRules === false ? false : $type === 'update' && $this->updateOnlyChanged;
        if ($row instanceof Entity\Entity) {
            $row = $row->toRawArray($onlyChanged);
        } elseif (is_object($row)) {
            $row = get_object_vars($row);
        }
        if (!$this->allowEmptyInserts && $row === []) {
            throw Database\Exceptions\DataException::forEmptyDataset($type);
        }
        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? ($this->dateFormat === 'int' ? $value->getTimestamp() : $value->format($this->dateFormat === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s')) : $value, $row);
    }
    private function protected_(array $row): array
    {
        if (!$this->protectFields) {
            return $row;
        }
        if ($this->allowedFields === []) {
            throw Database\Exceptions\DataException::forInvalidAllowedFields($this::class);
        }
        return array_intersect_key($row, array_flip($this->allowedFields));
    }

    public function insert($row = null, bool $returnID = true)
    {
        if (isset($this->tempData_['data'])) {
            $row = $row === null ? $this->tempData_['data'] : [...$this->tempData_['data'], ...$this->transform_($row, 'insert')];
        }
        $escape = $this->tempData_['escape'] ?? [];
        $this->tempData_ = [];
        $this->insertId_ = 0;
        // All the rules count for an insert, also those of fields that are not given.
        $clean = $this->cleanValidationRules;
        $this->cleanValidationRules = false;
        $row = $this->transform_($row, 'insert');
        if (!$this->skipValidation && !$this->validate($row)) {
            $this->cleanValidationRules = $clean;
            return false;
        }
        $this->cleanValidationRules = $clean;
        $data = $this->protected_($row);
        if (!$this->allowEmptyInserts && $data === []) {
            throw Database\Exceptions\DataException::forEmptyDataset('insert');
        }
        $date = $this->now();
        if ($this->useTimestamps) {
            foreach ([$this->createdField, $this->updatedField] as $field) {
                if ($field !== '' && !array_key_exists($field, $data)) {
                    $data[$field] = $date;
                }
            }
        }
        $data = $this->tell('beforeInsert', ['data' => $data])['data'];
        if (!$this->useAutoIncrement && !isset($data[$this->primaryKey])) {
            throw Database\Exceptions\DataException::forEmptyPrimaryKey('insert');
        }
        $builder = $this->builder();
        foreach ($data as $key => $value) {
            $builder->set($key, $value, $escape[$key] ?? null);
        }
        $done = $builder->insert();
        if ($done) {
            $this->insertId_ = $this->useAutoIncrement ? $this->db->insertID() : $data[$this->primaryKey];
        }
        $this->tell('afterInsert', ['id' => $this->insertId_, 'data' => $data, 'result' => $done]);
        $this->finish();
        return !$done ? $done : ($returnID ? $this->insertId_ : $done);
    }
    public function update($id = null, $row = null): bool
    {
        if (isset($this->tempData_['data'])) {
            $row = $row === null ? $this->tempData_['data'] : [...$this->tempData_['data'], ...$this->transform_($row, 'update')];
        }
        $escape = $this->tempData_['escape'] ?? [];
        $this->tempData_ = [];
        if ($id !== null && !is_array($id)) {
            $id = [$id];
        }
        $row = $this->transform_($row, 'update');
        if (!$this->skipValidation && !$this->validate($row)) {
            return false;
        }
        $data = $this->protected_($row);
        if ($data === []) {
            throw Database\Exceptions\DataException::forEmptyDataset('update');
        }
        if ($this->useTimestamps && $this->updatedField !== '' && !array_key_exists($this->updatedField, $data)) {
            $data[$this->updatedField] = $this->now();
        }
        $data = $this->tell('beforeUpdate', ['id' => $id, 'data' => $data])['data'];
        $builder = $this->builder();
        if (is_array($id) && $id !== []) {
            $builder->whereIn("{$this->table}.{$this->primaryKey}", $id);
        }
        foreach ($data as $key => $value) {
            $builder->set($key, $value, $escape[$key] ?? null);
        }
        if (!$builder->isFiltered_()) {
            throw new Database\Exceptions\DatabaseException('Updates are not allowed unless they contain a "where" or "like" clause.');
        }
        $done = $builder->update();
        $this->tell('afterUpdate', ['id' => $id, 'data' => $data, 'result' => $done]);
        $this->finish();
        return $done;
    }
    public function getIdValue($row)
    {
        return match (true) { $row instanceof Entity\Entity => $row->toRawArray()[$this->primaryKey] ?? null, is_object($row) => $row->{$this->primaryKey} ?? null, default => $row[$this->primaryKey] ?? null };
    }
    public function save($row): bool
    {
        if ($row === []) {
            return true;
        }
        $id = $this->getIdValue($row);
        // Without an automatic key it asks the database whether the row is there.
        if (!in_array($id, [null, [], ''], true) && ($this->useAutoIncrement || $this->where($this->primaryKey, $id)->countAllResults() === 1)) {
            return $this->update($id, $row);
        }
        $response = $this->insert($row, false);
        return $response !== false;
    }
    public function delete($id = null, bool $purge = false)
    {
        $ids = $id === null ? null : (array) $id;
        $builder = $this->builder();
        if ($ids !== null) {
            $builder->whereIn($this->primaryKey, $ids);
        }
        $this->tell('beforeDelete', ['id' => $ids, 'purge' => $purge]);
        if (!$builder->isFiltered_()) {
            throw new Database\Exceptions\DatabaseException('Deletes are not allowed unless they contain a "where" or "like" clause.');
        }
        if ($this->useSoftDeletes && !$purge) {
            $builder->where($this->deletedField, null);
            $set = [$this->deletedField => $this->now()];
            if ($this->useTimestamps && $this->updatedField !== '') {
                $set[$this->updatedField] = $this->now();
            }
            $done = $builder->update($set);
        } else {
            $done = $builder->delete();
        }
        $this->finish();
        $this->tell('afterDelete', ['id' => $ids, 'purge' => $purge, 'result' => $done, 'data' => null]);
        return $done;
    }
    public function increment(string $column, int $value = 1) { $done = $this->builder()->increment($column, $value); $this->finish(); return $done; }
    public function decrement(string $column, int $value = 1) { $done = $this->builder()->decrement($column, $value); $this->finish(); return $done; }

    public function __call(string $name, array $params)
    {
        if (in_array($name, self::NOT_MODELLED, true)) {
            \TlaPhp\unsupported("CodeIgniter\\Model::{$name}() is not modelled");
        }
        if (in_array($name, Database\BaseBuilder::NOT_MODELLED, true)) {
            \TlaPhp\unsupported("CodeIgniter\\Database\\BaseBuilder::{$name}() is not modelled");
        }
        if (method_exists($this->db, $name)) {
            return $this->db->{$name}(...$params);
        }
        if (!method_exists(Database\BaseBuilder::class, $name)) {
            throw new \BadMethodCallException('Call to undefined method ' . $this::class . '::' . $name);
        }
        $result = $this->builder()->{$name}(...$params);
        return $result instanceof Database\BaseBuilder ? $this : $result;
    }
}
}

namespace CodeIgniter\Validation {
/** Validation\Validation with the rule sets Rules and FormatRules, for fields without dots; what is not here is refused by name. */
class Validation
{
    const MESSAGES = [
        'alpha' => 'The {field} field may only contain alphabetical characters.', 'alpha_dash' => 'The {field} field may only contain alphanumeric, underscore, and dash characters.',
        'alpha_numeric' => 'The {field} field may only contain alphanumeric characters.', 'decimal' => 'The {field} field must contain a decimal number.',
        'differs' => 'The {field} field must differ from the {param} field.', 'equals' => 'The {field} field must be exactly: {param}.',
        'exact_length' => 'The {field} field must be exactly {param} characters in length.', 'greater_than' => 'The {field} field must contain a number greater than {param}.',
        'greater_than_equal_to' => 'The {field} field must contain a number greater than or equal to {param}.', 'hex' => 'The {field} field may only contain hexadecimal characters.',
        'in_list' => 'The {field} field must be one of: {param}.', 'integer' => 'The {field} field must contain an integer.', 'is_natural' => 'The {field} field must only contain digits.',
        'is_natural_no_zero' => 'The {field} field must only contain digits and must be greater than zero.', 'is_not_unique' => 'The {field} field must contain a previously existing value in the database.',
        'is_unique' => 'The {field} field must contain a unique value.', 'less_than' => 'The {field} field must contain a number less than {param}.',
        'less_than_equal_to' => 'The {field} field must contain a number less than or equal to {param}.', 'matches' => 'The {field} field does not match the {param} field.',
        'max_length' => 'The {field} field cannot exceed {param} characters in length.', 'min_length' => 'The {field} field must be at least {param} characters in length.',
        'not_equals' => 'The {field} field cannot be: {param}.', 'not_in_list' => 'The {field} field must not be one of: {param}.', 'numeric' => 'The {field} field must contain only numbers.',
        'regex_match' => 'The {field} field is not in the correct format.', 'required' => 'The {field} field is required.', 'string' => 'The {field} field must be a valid string.',
        'valid_email' => 'The {field} field must contain a valid email address.',
    ];
    private array $rules = [];
    private array $customErrors = [];
    private array $errors = [];

    public function reset(): static { [$this->rules, $this->customErrors, $this->errors] = [[], [], []]; return $this; }
    public function getErrors(): array { return $this->errors; }
    public function setRules(array $rules, array $errors = []): static
    {
        $this->customErrors = $errors;
        $made = [];
        foreach ($rules as $field => $rule) {
            if (is_array($rule)) {
                if (array_key_exists('errors', $rule)) {
                    $this->customErrors[$field] = $rule['errors'];
                    unset($rule['errors']);
                }
                if (!array_key_exists('rules', $rule)) {
                    $rule = ['rules' => $rule];
                }
            }
            if (is_string($rule)) {
                $rule = ['rules' => $rule];
            }
            if (is_string($rule['rules'])) {
                $rule['rules'] = $this->splitRules($rule['rules']);
            }
            $made[$field] = $rule;
        }
        $this->rules = $made;
        return $this;
    }
    /** A pipe inside brackets does not split. */
    private function splitRules(string $rules): array
    {
        if (!str_contains($rules, '|')) {
            return [$rules];
        }
        $made = [];
        $length = strlen($rules);
        $cursor = 0;
        while ($cursor < $length) {
            $pos = strpos($rules, '|', $cursor);
            $pos = $pos === false ? $length : $pos;
            $rule = substr($rules, $cursor, $pos - $cursor);
            while (substr_count($rule, '[') - substr_count($rule, '\[') !== substr_count($rule, ']') - substr_count($rule, '\]')) {
                $next = strpos($rules, '|', $cursor + strlen($rule) + 1);
                $pos = $next === false ? $length : $next;
                $rule = substr($rules, $cursor, $pos - $cursor);
            }
            $made[] = $rule;
            $cursor += strlen($rule) + 1;
        }
        return array_values(array_unique($made));
    }
    public function check($value, $rules, array $errors = []): bool
    {
        return (new self())->setRules(['check' => ['label' => null, 'rules' => $rules, 'errors' => $errors]], [])->run(['check' => $value]);
    }

    public function run(array $data): bool
    {
        $this->data_ = $data;
        if ($this->rules === []) {
            return false;
        }
        $this->rules = $this->fillPlaceholders($this->rules, $data);
        foreach ($this->rules as $field => $setup) {
            $field = (string) $field;
            if (str_contains($field, '*') || str_contains($field, '.')) {
                \TlaPhp\unsupported("The validation of the field {$field}, with a dot or a *, is not modelled");
            }
            $this->processRules($field, $setup['label'] ?? $field, $data[$field] ?? null, $setup['rules'], $data);
        }
        return $this->errors === [];
    }
    private array $data_ = [];

    /** A placeholder {id} takes the value of the field id of the data, which must have rules itself and a value that passes them. */
    private function fillPlaceholders(array $rules, array $data): array
    {
        foreach ($rules as $name => $setup) {
            foreach ($setup['rules'] as $at => $row) {
                if (!is_string($row)) {
                    continue;
                }
                $isRegex = str_starts_with($row, 'regex_match[');
                preg_match_all($isRegex ? '/\{\{((?:(?![{}]).)+?)\}\}/' : '/{(.+?)}/', $row, $matches);
                foreach (array_intersect($matches[1], array_keys($data)) as $field) {
                    $placeholderRules = $rules[$field]['rules'] ?? null;
                    if ($placeholderRules === null) {
                        throw new \CodeIgniter\Exceptions\LogicException('No validation rules for the placeholder: "' . $field . '". You must set the validation rules for the field. See <https://codeigniter4.github.io/userguide/libraries/validation.html#validation-placeholders>.');
                    }
                    foreach ($placeholderRules as $placeholderRule) {
                        if (is_string($placeholderRule) && array_intersect($this->placeholdersOf($placeholderRule), array_keys($data)) !== []) {
                            throw new \CodeIgniter\Exceptions\LogicException('The placeholder field cannot use placeholder: ' . $field);
                        }
                    }
                    if (!$this->check($data[$field], $placeholderRules)) {
                        continue;
                    }
                    $row = str_replace($isRegex ? '{{' . $field . '}}' : '{' . $field . '}', (string) $data[$field], $row);
                }
                $rules[$name]['rules'][$at] = $row;
            }
        }
        return $rules;
    }
    private function placeholdersOf(string $rule): array
    {
        preg_match_all(str_starts_with($rule, 'regex_match[') ? '/\{\{((?:(?![{}]).)+?)\}\}/' : '/{(.+?)}/', $rule, $matches);
        return $matches[1];
    }

    /** The first rule that fails sets the error of the field; if_exist and permit_empty can end it at once. */
    private function processRules(string $field, ?string $label, $value, array $rules, array $data): void
    {
        if (in_array('if_exist', $rules, true)) {
            if (!array_key_exists($field, $data)) {
                return;
            }
            $rules = array_values(array_filter($rules, fn ($rule) => $rule !== 'if_exist'));
        }
        if (in_array('permit_empty', $rules, true)) {
            if (!in_array('required', $rules, true) && (is_array($value) ? $value === [] : trim((string) $value) === '')) {
                foreach ($rules as $rule) {
                    if (is_string($rule) && preg_match('/^(required_with|required_without)\[/', $rule) === 1) {
                        \TlaPhp\unsupported('permit_empty with ' . $rule . ' is not modelled');
                    }
                }
                return;
            }
            $rules = array_values(array_filter($rules, fn ($rule) => $rule !== 'permit_empty'));
        }
        foreach ($rules as $rule) {
            if (!is_string($rule)) {
                \TlaPhp\unsupported('A validation rule that is a function is not modelled');
            }
            $param = null;
            if (preg_match('/(.*?)\[(.*)\]/', $rule, $match) === 1) {
                [, $rule, $param] = $match;
            }
            if (!$this->passes($rule, $value, $param, $data)) {
                $shown = is_array($value) ? json_encode($value) : (string) $value;
                $this->errors[$field] = $this->message($rule, $field, $label, $param, $shown);
                return;
            }
        }
    }
    private function message(string $rule, string $field, ?string $label, ?string $param, string $value): string
    {
        $text = $this->customErrors[$field][$rule] ?? self::MESSAGES[$rule];
        return strtr($text, ['{field}' => $label === null || $label === '' ? $field : $label, '{param}' => $param ?? '', '{value}' => $value]);
    }
    private function passes(string $rule, $value, ?string $param, array $data): bool
    {
        $text = $value === null || is_string($value) ? $value : (is_array($value) ? $value : (string) $value);
        return match ($rule) {
            'required' => $value === null ? false : (is_object($value) ? true : (is_array($value) ? $value !== [] : trim((string) $value) !== '')),
            'min_length' => is_numeric($param) && $param <= mb_strlen($text ?? ''),
            'max_length' => is_numeric($param) && $param >= mb_strlen($text ?? ''),
            'exact_length' => in_array(mb_strlen($text ?? ''), array_map('intval', array_filter(explode(',', $param), 'is_numeric')), true),
            'greater_than' => is_numeric($text) && $text > $param,
            'greater_than_equal_to' => is_numeric($text) && $text >= $param,
            'less_than' => is_numeric($text) && $text < $param,
            'less_than_equal_to' => is_numeric($text) && $text <= $param,
            'equals' => $text === $param,
            'not_equals' => $text !== $param,
            'matches' => array_key_exists($param, $data) && $data[$param] !== null && $text === $data[$param],
            'differs' => array_key_exists($param, $data) && $text !== $data[$param],
            'in_list' => in_array($text, array_map('trim', explode(',', $param)), true),
            'not_in_list' => !in_array($text, array_map('trim', explode(',', $param)), true),
            'integer' => preg_match('/\A[\-+]?\d+\z/', (string) $text) === 1,
            'numeric', 'decimal' => preg_match('/\A[-+]?(?:\d*+\.)?+\d++\z/', (string) $text) === 1,
            'is_natural' => ctype_digit((string) $text),
            'is_natural_no_zero' => (string) $text !== '0' && ctype_digit((string) $text),
            'alpha' => ctype_alpha((string) $text),
            'alpha_numeric' => ctype_alnum((string) $text),
            'alpha_dash' => $text !== null && preg_match('/\A[a-z0-9_-]+\z/i', (string) $text) === 1,
            'hex' => ctype_xdigit((string) $text),
            'string' => is_string($value),
            'regex_match' => preg_match(str_starts_with($param, '/') ? $param : "/{$param}/", (string) $text) === 1,
            'valid_email' => !(strlen((string) $text) > 254 && (strlen((string) $text) > 1016 || mb_strlen((string) $text) > 254)) && filter_var((string) $text, FILTER_VALIDATE_EMAIL) !== false,
            'is_unique' => $this->isUnique($text, $param, true),
            'is_not_unique' => $this->isUnique($text, $param, false),
            default => \TlaPhp\unsupported("The validation rule {$rule} is not modelled"),
        };
    }
    /** `table.field,ignoreField,ignoreValue`: one query, as Rules::is_unique() and is_not_unique() send it. */
    private function isUnique($value, string $param, bool $wantNone): bool
    {
        [$field, $extraField, $extraValue] = array_pad(explode(',', $param), 3, null);
        $parts = explode('.', $field, 3);
        if (count($parts) === 3) {
            \TlaPhp\unsupported('is_unique with a database group is not modelled');
        }
        if (count($parts) !== 2) {
            throw new \CodeIgniter\Exceptions\InvalidArgumentException('The field must be in the format "table.field" or "dbGroup.table.field".');
        }
        $builder = db_connect()->table($parts[0])->select('1')->where($parts[1], $value === null ? null : (string) $value)->limit(1);
        if ($extraField !== null && $extraField !== '' && $extraValue !== null && $extraValue !== '' && preg_match('/^\{(\w+)\}$/', $extraValue) !== 1) {
            $builder = $wantNone ? $builder->where("{$extraField} !=", $extraValue) : $builder->where($extraField, $extraValue);
        }
        $found = $builder->get()->getRow();
        return $wantNone ? $found === null : $found !== null;
    }
}
}

namespace CodeIgniter\Exceptions {
class RuntimeException extends \RuntimeException {}
class InvalidArgumentException extends \InvalidArgumentException {}
class LogicException extends \LogicException {}
class FrameworkException extends RuntimeException {}
class PageNotFoundException extends RuntimeException { public static function forPageNotFound(?string $message = null) { return new self($message ?? 'Page Not Found', 404); } }
class ModelException extends \RuntimeException {}
}
namespace CodeIgniter\Database\Exceptions {
interface ExceptionInterface extends \Throwable {}
class DatabaseException extends \CodeIgniter\Exceptions\RuntimeException implements ExceptionInterface { protected $code = 8; }
class DataException extends \RuntimeException implements ExceptionInterface
{
    public static function forEmptyDataset(string $mode) { return new self("There is no data to {$mode}."); }
    public static function forEmptyPrimaryKey(string $mode) { return new self("There is no primary key defined when trying to make {$mode}."); }
    public static function forInvalidAllowedFields(string $model) { return new self("Allowed fields must be specified for model: \"{$model}\""); }
    public static function forInvalidMethodTriggered(string $method) { return new self("\"{$method}\" is not a valid Model Event callback."); }
}
}

namespace CodeIgniter\Database {

class RawSql { private string $string; public function __construct(string $sqlString) { $this->string = $sqlString; } public function __toString(): string { return $this->string; } }
class Config { const NOT_MODELLED = ['forge', 'seeder']; public static function connect($group = null, bool $getShared = true) { return db_connect(); } }
interface ConnectionInterface { const MODELLED_BY = BaseConnection::class; }
interface ResultInterface {}

class BaseConnection implements ConnectionInterface
{
    const IS_SHARED = true;
    public $transDepth_ = 0;
    public $transEnabled = true;
    public $transStrict = true;
    private bool $status = true;
    private bool $throws = false;
    private bool $isLost = false;
    private bool $testMode = false;
    private $insertId = 0;
    private int $affected = 0;
    private array $error = ['code' => 0, 'message' => ''];
    private bool $debug_ = true;

    public function __construct(bool $debug = true) { $this->debug_ = $debug; }
    public function isDebug_(): bool { return $this->debug_; }

    /** With `strictOn` false, as in the configuration of a new project, MySQL makes values fit: it cuts what is too long. */
    private static function isStrict(): bool
    {
        $config = class_exists('Config\\Database') ? \CodeIgniter\ModelledApplication::shared('Config\\Database') : null;
        $isStrict = ($config === null ? [] : $config->{$config->defaultGroup ?? 'default'} ?? [])['strictOn'] ?? true;
        if (!$isStrict) {
            \TlaPhp\note('strictOn is false: the database cuts or changes a value that does not fit its column, without an error.');
        }
        return $isStrict;
    }
    /** Outside a transaction an error is an exception. Inside one it is only noted, unless transException(true). */
    public function run_(string $operation, mixed ...$arguments): mixed
    {
        try {
            $result = \TlaPhp\op($operation, ...(self::isStrict() ? $arguments : \TlaPhp\Php\Db::withoutStrict($operation, $arguments)));
        } catch (\TlaPhp\Php\DatabaseError $error) {
            return $this->fail_($error->errno, $error->text, $error->kind, $error);
        }
        $this->error = ['code' => 0, 'message' => ''];
        if (is_array($result) && isset($result['ids'])) {
            $this->insertId = \TlaPhp\Php\Db::lastId($result['ids'], $this->insertId);
            $this->affected = $result['count'];
            return $result['rows'] ?? true;
        }
        if (is_int($result)) {
            $this->affected = $result;
            return true;
        }
        return $result;
    }
    /** What the server said is kept until the next statement that works. A failure throws when DBDebug is on and no transaction is open, or transException(true) says so; otherwise it is false. */
    private function fail_(int $errno, string $text, string $kind, ?\Throwable $previous): bool
    {
        $this->error = ['code' => $errno, 'message' => $text];
        $this->affected = -1;
        if ($this->transDepth_ > 0) {
            $this->status = false;
            if ($kind === 'deadlock' && !\TlaPhp\Php\Db::isPostgres()) {
                // The server has rolled back; what follows is in a new transaction that is never committed.
                $this->isLost = true;
                \TlaPhp\op('rollback');
                \TlaPhp\op('begin');
            }
        }
        if (!$this->debug_ || ($this->transDepth_ > 0 && !$this->throws)) {
            return false;
        }
        while ($this->transDepth_ > 0) {
            $this->transComplete();
        }
        throw new Exceptions\DatabaseException($text, $errno, $previous);
    }
    /** An error that MySQL finds when it parses the statement, as `IN ()`. */
    public function syntaxError_(): bool
    {
        if (\TlaPhp\Php\Db::isPostgres()) {
            return $this->fail_(7, 'ERROR:  syntax error at or near ")"', 'syntax', null);
        }
        return $this->fail_(1064, 'You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near \')\' at line 3', 'syntax', null);
    }
    public function table($tableName): BaseBuilder { return new BaseBuilder($tableName, $this); }
    public function query(string $sql, $binds = null, bool $setEscapeFlags = true, string $queryClass = '')
    {
        $values = $binds === null ? [] : (is_array($binds) ? $binds : [$binds]);
        // A list replaces its mark with parentheses and all.
        $sql = preg_replace(['/\bin\s+(\?|:\w+:)/i', '/:(\w+):/'], ['in ($1)', ':$1'], $sql);
        $result = $this->run_('sql', $sql, $values);
        return is_array($result) ? new BaseResult($result, ['sql', $sql, $values]) : $result;
    }
    public function simpleQuery(string $sql) { return $this->query($sql); }
    public function insertID() { return $this->insertId; }
    public function affectedRows(): int { return $this->affected; }
    public function error(): array { return $this->error; }
    /** mysqli::real_escape_string() */
    public function escapeString($str) { return is_string($str) ? (\TlaPhp\Php\Db::isPostgres() ? str_replace("'", "''", $str) : strtr($str, ["\0" => '\0', "\n" => '\n', "\r" => '\r', '\\' => '\\\\', "'" => "\\'", '"' => '\"', "\x1a" => '\Z'])) : $str; }
    public function escape($str) { return is_string($str) ? "'" . $this->escapeString($str) . "'" : ($str === null ? 'NULL' : (is_bool($str) ? (int) $str : $str)); }
    public function tableExists(string $tableName, bool $cached = true): bool { return \TlaPhp\op('columns', $tableName) !== null; }
    public function fieldExists(string $fieldName, string $tableName): bool { return in_array($fieldName, \TlaPhp\op('columns', $tableName)['names'] ?? [], true); }
    public function getDatabase(): string { return 'app'; }
    public function getPlatform(): string { return \TlaPhp\Php\Db::isPostgres() ? 'Postgre' : 'MySQLi'; }
    public function close() {}
    public function reconnect() {}

    public function transException(bool $transException) { $this->throws = $transException; return $this; }
    public function transStrict(bool $mode = true) { $this->transStrict = $mode; return $this; }
    public function transOff() { $this->transEnabled = false; }
    public function transStart(bool $testMode = false): bool { return $this->transEnabled && $this->transBegin($testMode); }
    public function transBegin(bool $testMode = false): bool
    {
        if (!$this->transEnabled) {
            return false;
        }
        // Inside another it is only counted.
        if ($this->transDepth_ > 0) {
            $this->transDepth_++;
            return true;
        }
        \TlaPhp\op('begin');
        $this->error = ['code' => 0, 'message' => ''];
        $this->testMode = $testMode;
        $this->isLost = false;
        $this->transDepth_ = 1;
        return true;
    }
    public function transComplete(): bool
    {
        if (!$this->transEnabled) {
            return false;
        }
        if (!$this->status || $this->testMode) {
            $this->transRollback();
            if (!$this->transStrict) {
                $this->status = true;
            }
            return false;
        }
        return $this->transCommit();
    }
    public function transStatus(): bool { return $this->status; }
    public function resetTransStatus() { $this->status = true; return $this; }
    public function transCommit(): bool
    {
        if (!$this->transEnabled || $this->transDepth_ === 0) {
            return false;
        }
        if ($this->transDepth_ === 1 && $this->isLost) {
            $this->transRollback();
            return false;
        }
        if ($this->transDepth_ === 1) {
            \TlaPhp\op('commit');
            $this->error = ['code' => 0, 'message' => ''];
        }
        $this->transDepth_--;
        return true;
    }
    public function transRollback(): bool
    {
        if (!$this->transEnabled || $this->transDepth_ === 0) {
            return false;
        }
        if ($this->transDepth_ === 1) {
            \TlaPhp\op('rollback');
            $this->error = ['code' => 0, 'message' => ''];
        }
        $this->transDepth_--;
        return true;
    }
}

/** Rows come as MySQL gives them without `numberNative`: numbers are strings. */
class BaseResult implements ResultInterface
{
    private array $rows;
    private int $at = 0;
    private int $current = 0;
    private array $query_;
    public function __construct(array $rows, array $query) { $this->query_ = $query; $this->rows = array_map(fn ($row) => array_map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value, $row), $rows); }
    public function getResultArray(): array { return $this->rows; }
    public function getResultObject(): array { return array_map(fn ($row) => (object) $row, $this->rows); }
    public function getResult(string $type = 'object'): array { return match ($type) { 'array' => $this->rows, 'object' => $this->getResultObject(), default => \TlaPhp\unsupported('getResult() with a class is not modelled') }; }
    /** A row that is not there gives the current one: the last that was asked for. */
    public function getRowArray(int $n = 0)
    {
        if ($this->rows === []) {
            return null;
        }
        if ($n !== $this->current && isset($this->rows[$n])) {
            $this->current = $n;
        }
        return $this->rows[$this->current] ?? null;
    }
    public function getRowObject(int $n = 0) { $row = $this->getRowArray($n); return $row === null ? null : (object) $row; }
    public function getRow($n = 0, string $type = 'object') { if (!is_numeric($n)) { $row = $this->getRowArray(); return $row !== null && array_key_exists($n, $row) ? $row[$n] : null; } return match ($type) { 'array' => $this->getRowArray((int) $n), 'object' => $this->getRowObject((int) $n), default => \TlaPhp\unsupported('getRow() with a class is not modelled') }; }
    public function getFirstRow(string $type = 'object') { return $this->rows === [] ? null : $this->getResult($type)[0]; }
    public function getLastRow(string $type = 'object') { return $this->rows === [] ? null : $this->getResult($type)[count($this->rows) - 1]; }
    public function getUnbufferedRow(string $type = 'object') { $row = $this->rows[$this->at++] ?? null; return $row === null || $type === 'array' ? $row : (object) $row; }
    public function getNumRows(): int { return count($this->rows); }
    public function getFieldNames(): array { return \TlaPhp\Php\Db::columnsOf(...$this->query_); }
    public function getFieldCount(): int { return count($this->getFieldNames()); }
    public function freeResult() {}
}

class BaseBuilder
{
    const NOT_MODELLED = ['union', 'unionAll', 'upsert', 'upsertBatch', 'updateBatch', 'deleteBatch', 'replace', 'getCompiledSelect', 'getCompiledInsert', 'getCompiledUpdate', 'getCompiledDelete', 'truncate', 'emptyTable', 'when', 'whenNot', 'lockForUpdate', 'sharedLock'];
    private BaseConnection $db;
    private string $table;
    private string $alias;
    private array $columns = [];
    private bool $isDistinct = false;
    private array $joins = [];
    /** @var list<list<array{string, ?array}>> conditions by open group */
    private array $where = [[]];
    private array $groupKinds = [];
    private array $having = [];
    private array $group = [];
    private array $order = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private array $set = [];
    private bool $emptyIn_ = false;

    public function __construct(string $tableName, $db)
    {
        $this->db = $db;
        [$this->table, $this->alias] = self::name($tableName);
    }
    private static function name(string $text): array { $parts = preg_split('/\s+(?:as\s+)?/i', trim($text)); return [$parts[0], $parts[1] ?? $parts[0]]; }
    public function db() { return $this->db; }
    public function getTable(): string { return $this->table; }
    public function isFiltered_(): bool { return $this->where !== [[]]; }
    public function isOrdered_(): bool { return $this->order !== []; }
    public function isSet_(): bool { return $this->set !== []; }
    public function resetQuery() { $this->columns = $this->joins = $this->having = $this->group = $this->order = $this->set = $this->groupKinds = []; $this->where = [[]]; $this->limit = $this->offset = null; $this->isDistinct = false; $this->emptyIn_ = false; return $this; }

    public function select($select = '*', ?bool $escape = null) { foreach ((array) $select as $one) { $this->columns = [...$this->columns, ...\TlaPhp\sql('columns', (string) $one, [])]; } return $this; }
    private function total(string $function, string $select, string $alias) { $this->columns[] = [\TlaPhp\Php\Db::call($function, $select), $alias === '' ? $select : $alias]; return $this; }
    public function selectSum(string $select = '', string $alias = '') { return $this->total('sum', $select, $alias); }
    public function selectMax(string $select = '', string $alias = '') { return $this->total('max', $select, $alias); }
    public function selectMin(string $select = '', string $alias = '') { return $this->total('min', $select, $alias); }
    public function selectAvg(string $select = '', string $alias = '') { return $this->total('avg', $select, $alias); }
    public function selectCount(string $select = '', string $alias = '') { return $this->total('count', $select, $alias); }
    public function distinct(bool $val = true) { $this->isDistinct = $val; return $this; }
    public function join(string $table, $cond, string $type = '', ?bool $escape = null)
    {
        $type = match (strtolower(trim($type))) { 'left', 'left outer' => 'left', 'right', 'right outer' => 'right', 'outer', 'full outer', 'full' => \TlaPhp\unsupported("A {$type} join is not modelled"), default => 'inner' };
        $this->joins[] = [$type, self::name($table), \TlaPhp\Php\Db::parse((string) $cond)];
        return $this;
    }

    private static function test($key, $value, bool $hasValue): array
    {
        if ($key instanceof RawSql) {
            return \TlaPhp\Php\Db::parse((string) $key);
        }
        if ($value instanceof \Closure || $value instanceof BaseBuilder) {
            \TlaPhp\unsupported('A subquery in where() is not modelled');
        }
        if ($hasValue && $value !== null) {
            $operator = '=';
            if (preg_match('/^(.+?)\s*(>=|<=|<>|!=|=|<|>|(?<=\s)not like|(?<=\s)like)$/i', trim($key), $match) === 1) {
                [, $key, $operator] = $match;
            }
            $value = $value instanceof RawSql ? \TlaPhp\Php\Db::parse((string) $value) : ['val', is_bool($value) ? (int) $value : $value];
            $column = \TlaPhp\Php\Db::parse(trim($key));
            return match (strtolower($operator)) { 'like' => ['like', $column, $value], 'not like' => ['not', ['like', $column, $value]], '!=' => ['op', '<>', $column, $value], default => ['op', $operator, $column, $value] };
        }
        if (preg_match('/^([\w.`]+)\s*(=|!=|<>)?$/', trim($key), $match) === 1) {
            $isNull = ['null', \TlaPhp\Php\Db::parse($match[1])];
            return in_array($match[2] ?? '=', ['', '='], true) ? $isNull : ['not', $isNull];
        }
        return \TlaPhp\Php\Db::parse($key);
    }
    private function add(string $operator, ?array $test): static { $this->where[count($this->where) - 1][] = [$operator, $test]; return $this; }
    private function addAll(string $operator, $key, $value, bool $hasValue): static
    {
        foreach (is_array($key) ? $key : [null] as $name => $one) {
            $this->add($operator, is_array($key) ? self::test($name, $one, true) : self::test($key, $value, $hasValue));
        }
        return $this;
    }
    public function where($key, $value = null, ?bool $escape = null) { return $this->addAll('and', $key, $value, $value !== null); }
    public function orWhere($key, $value = null, ?bool $escape = null) { return $this->addAll('or', $key, $value, $value !== null); }
    private function in_(string $operator, string $key, $values, bool $isNot): static
    {
        if (!is_array($values)) {
            \TlaPhp\unsupported('whereIn() with a subquery is not modelled');
        }
        if ($values === []) {
            // 4.7 does not look: the statement has `IN ()` and MySQL refuses it when it runs.
            $this->emptyIn_ = true;
            return $this->add($operator, \TlaPhp\Php\Db::parse('1 = 0'));
        }
        $test = \TlaPhp\Php\Db::in($key, $values);
        return $this->add($operator, $isNot ? ['not', $test] : $test);
    }
    public function whereIn(?string $key = null, $values = null, ?bool $escape = null) { return $this->in_('and', $key, $values, false); }
    public function orWhereIn(?string $key = null, $values = null, ?bool $escape = null) { return $this->in_('or', $key, $values, false); }
    public function whereNotIn(?string $key = null, $values = null, ?bool $escape = null) { return $this->in_('and', $key, $values, true); }
    public function orWhereNotIn(?string $key = null, $values = null, ?bool $escape = null) { return $this->in_('or', $key, $values, true); }
    private static function pattern(string $match, string $side): string { return match ($side) { 'before' => "%{$match}", 'after' => "{$match}%", 'none' => $match, default => "%{$match}%" }; }
    public function like($field, string $match = '', string $side = 'both', ?bool $escape = null, bool $insensitiveSearch = false) { return $this->add('and', ['like', ['col', $field], ['val', self::pattern($match, $side)]]); }
    public function orLike($field, string $match = '', string $side = 'both', ?bool $escape = null, bool $insensitiveSearch = false) { return $this->add('or', ['like', ['col', $field], ['val', self::pattern($match, $side)]]); }
    public function notLike($field, string $match = '', string $side = 'both', ?bool $escape = null, bool $insensitiveSearch = false) { return $this->add('and', ['not', ['like', ['col', $field], ['val', self::pattern($match, $side)]]]); }
    private function open(string $kind): static { $this->groupKinds[] = $kind; $this->where[] = []; return $this; }
    public function groupStart() { return $this->open('and'); }
    public function orGroupStart() { return $this->open('or'); }
    public function notGroupStart() { return $this->open('and not'); }
    public function groupEnd()
    {
        $kind = array_pop($this->groupKinds);
        $test = self::fold(array_pop($this->where));
        return $this->add($kind === 'or' ? 'or' : 'and', $kind === 'and not' ? ['not', $test] : $test);
    }
    /** `and` binds tighter than `or`, as in the SQL that is written. */
    private static function fold(array $tests): ?array
    {
        $any = [];
        $all = null;
        foreach ($tests as [$operator, $test]) {
            if ($operator === 'or' && $all !== null) {
                $any[] = $all;
                $all = $test;
            } else {
                $all = $all === null ? $test : ['and', $all, $test];
            }
        }
        return \TlaPhp\Php\Db::join('or', [...$any, $all]);
    }
    public function groupBy($by, ?bool $escape = null) { foreach (is_array($by) ? $by : explode(',', $by) as $one) { $this->group[] = ['col', trim($one)]; } return $this; }
    public function having($key, $value = null, ?bool $escape = null) { $this->having[] = self::test($key, $value, $value !== null); return $this; }
    public function orderBy(string $orderBy, string $direction = '', ?bool $escape = null)
    {
        if (strtoupper($direction) === 'RANDOM') {
            \TlaPhp\unsupported('A random order is not modelled');
        }
        $this->order = [...$this->order, ...\TlaPhp\sql('order', trim("{$orderBy} {$direction}"), [])];
        return $this;
    }
    /** Config\Feature::$limitZeroAsAll: true unless the application's class says no. */
    public static function zeroIsAll_(): bool { return !class_exists('Config\\Feature') || (\CodeIgniter\ModelledApplication::shared('Config\\Feature')->limitZeroAsAll ?? true); }
    public function limit(?int $value = null, ?int $offset = 0)
    {
        if ($value === 0 && self::zeroIsAll_()) {
            $value = null;
        }
        if ($value !== null) {
            $this->limit = $value;
        }
        if (!empty($offset)) {
            $this->offset = $offset;
        }
        return $this;
    }
    public function offset(int $offset) { $this->offset = $offset; return $this; }

    private function statement(array $parts = []): array
    {
        return \TlaPhp\Php\Db::select($this->table, $this->alias, $parts + [
            'distinct' => $this->isDistinct, 'columns' => $this->columns === [] ? [[['*'], null]] : $this->columns, 'joins' => $this->joins, 'where' => self::fold($this->where[0]), 'group' => $this->group,
            'having' => \TlaPhp\Php\Db::join('and', $this->having), 'order' => $this->order, 'limit' => \TlaPhp\Php\Db::count($this->limit), 'offset' => \TlaPhp\Php\Db::count($this->offset),
        ]);
    }
    public function get(?int $limit = null, int $offset = 0, bool $reset = true)
    {
        if ($limit !== null) {
            $this->limit($limit, $offset);
        }
        if ($this->emptyIn_) {
            $this->db->syntaxError_();
            $reset && $this->resetQuery();
            return false;
        }
        $statement = $this->statement();
        $rows = $this->db->run_('statement', $statement);
        if ($reset) {
            $this->resetQuery();
        }
        return $rows === false ? false : new BaseResult($rows, ['statement', $statement]);
    }
    public function getWhere($where = null, ?int $limit = null, ?int $offset = 0, bool $reset = true) { if ($where !== null) { $this->where($where); } return $this->get($limit, $offset, $reset); }
    public function countAllResults(bool $reset = true)
    {
        if ($this->group !== [] || $this->isDistinct) {
            $rows = $this->emptyIn_ ? false : $this->db->run_('statement', \TlaPhp\Php\Db::select($this->statement(['order' => [], 'limit' => null, 'offset' => null]), 'CI_count_all_results', ['columns' => [[['fn', 'count', [['*']], false], 'numrows']]]));
            $this->emptyIn_ && $this->db->syntaxError_();
            $reset && $this->resetQuery();
            return $rows === false ? 0 : $rows[0]['numrows'];
        }
        if ($this->emptyIn_) {
            $this->db->syntaxError_();
            $reset && $this->resetQuery();
            return 0;
        }
        $rows = $this->db->run_('statement', $this->statement(['columns' => [[['fn', 'count', [['*']], false], 'numrows']], 'order' => []]));
        if ($reset) {
            $this->resetQuery();
        }
        return $rows === false ? 0 : $rows[0]['numrows'];
    }
    public function countAll(bool $reset = true) { return (new BaseBuilder($this->table, $this->db))->countAllResults(); }

    public function set($key, $value = '', ?bool $escape = null)
    {
        foreach (is_array($key) || is_object($key) ? (array) $key : [$key => $value] as $name => $one) {
            $this->set[$name] = match (true) {
                $one instanceof RawSql, $escape === false && is_string($one) => \TlaPhp\Php\Db::parse((string) $one),
                is_bool($one) => ['val', (int) $one],
                is_object($one) => ['val', (string) $one],
                default => ['val', $one],
            };
        }
        return $this;
    }
    public function ignore(bool $ignore = true) { \TlaPhp\unsupported('ignore() is not modelled'); }
    public function insert($set = null, ?bool $escape = null)
    {
        if ($set !== null) {
            $this->set($set, '', $escape);
        }
        if ($this->set === []) {
            throw new Exceptions\DatabaseException('You must use the "set" method to insert an entry.');
        }
        $done = $this->db->run_('statement', \TlaPhp\Php\Db::insert($this->table, [$this->set]));
        $this->resetQuery();
        return $done;
    }
    /** Each batch is one statement; what is added is what the connection says it affected. */
    public function insertBatch($set = null, ?bool $escape = null, int $batchSize = 100)
    {
        $rows = array_map(fn ($row) => (array) $row, $set ?? []);
        if ($rows === []) {
            if ($this->db->isDebug_()) {
                throw new Exceptions\DatabaseException('insertBatch() has no data.');
            }
            return false;
        }
        $total = 0;
        foreach (array_chunk($rows, $batchSize === 0 ? count($rows) : $batchSize) as $batch) {
            $this->db->run_('statement', \TlaPhp\Php\Db::insert($this->table, $batch));
            $total += $this->db->affectedRows();
        }
        $this->resetQuery();
        return $total;
    }
    private function narrow(string $what): ?array
    {
        if ($this->limit !== null || $this->joins !== []) {
            \TlaPhp\unsupported("{$what}() with limit() or join() is not modelled");
        }
        return self::fold($this->where[0]);
    }
    public function update($set = null, $where = null, ?int $limit = null): bool
    {
        if ($set !== null) {
            $this->set($set);
        }
        if ($where !== null) {
            $this->where($where);
        }
        if ($this->set === []) {
            throw new Exceptions\DatabaseException('You must use the "set" method to update an entry.');
        }
        if ($this->emptyIn_) {
            $this->db->syntaxError_();
            $this->resetQuery();
            return false;
        }
        $done = $this->db->run_('statement', \TlaPhp\Php\Db::update($this->table, $this->set, $this->narrow('update'), $this->alias));
        $this->resetQuery();
        return $done;
    }
    public function increment(string $column, int $value = 1) { $this->set = [$column => ['op', '+', ['col', $column], ['val', $value]]]; return $this->update(); }
    public function decrement(string $column, int $value = 1) { $this->set = [$column => ['op', '-', ['col', $column], ['val', $value]]]; return $this->update(); }
    public function delete($where = '', ?int $limit = null, bool $resetData = true)
    {
        if ($where !== '') {
            $this->where($where);
        }
        if (!$this->isFiltered_()) {
            throw new Exceptions\DatabaseException('Deletes are not allowed unless they contain a "where" or "like" clause.');
        }
        if ($this->emptyIn_) {
            $this->db->syntaxError_();
            $this->resetQuery();
            return false;
        }
        $done = $this->db->run_('statement', \TlaPhp\Php\Db::delete($this->table, $this->narrow('delete'), $this->alias));
        $this->resetQuery();
        return $done;
    }
}

abstract class Migration
{
    protected $DBGroup;
    protected $db;
    protected $forge;
    public function __construct($forge = null) { $this->db = db_connect(); $this->forge = new Forge(); }
}
/** Declares the tables of the migrations. */
class Forge
{
    private array $columns = [];
    private ?string $id = null;
    private array $unique = [];
    private array $foreign = [];

    public function addField($fields)
    {
        if ($fields === 'id') {
            $this->id = 'id';
            $this->columns['id'] = ['type' => 'int', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0];
            return $this;
        }
        if (is_string($fields)) {
            \TlaPhp\unsupported("addField() with SQL is not modelled: {$fields}");
        }
        foreach ($fields as $name => $given) {
            if (is_int($name)) {
                $this->addField($given);
                continue;
            }
            $given = array_change_key_case($given, CASE_LOWER);
            $type = strtolower($given['type']);
            $default = $given['default'] ?? null;
            $constraint = is_array($given['constraint'] ?? null) ? array_values($given['constraint']) : (isset($given['constraint']) ? explode(',', (string) $given['constraint']) : []);
            $this->columns[$name] = [
                'type' => match (true) {
                    in_array($type, ['int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint', 'boolean', 'bool'], true) => 'int',
                    in_array($type, ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'enum', 'json', 'uuid'], true) => 'string',
                    in_array($type, ['decimal', 'numeric'], true) => 'decimal',
                    in_array($type, ['float', 'double', 'real'], true) => 'float',
                    in_array($type, ['datetime', 'timestamp'], true) => 'datetime',
                    $type === 'date' => 'date',
                    default => \TlaPhp\unsupported("The column type {$type} is not modelled"),
                },
                'nullable' => $given['null'] ?? false, 'unsigned' => $given['unsigned'] ?? false,
                'default' => $default instanceof RawSql ? (stripos((string) $default, 'CURRENT_TIMESTAMP') === 0 ? ['now'] : \TlaPhp\unsupported('This default is not modelled')) : (is_bool($default) ? (int) $default : $default),
                'scale' => $type === 'enum' ? 0 : (int) ($constraint[1] ?? 0),
            ] + ($type === 'enum' ? ['allowed' => array_map(fn ($one) => trim((string) $one, " '\""), $constraint)] : ($type === 'uuid' ? [] : \TlaPhp\column_size($type, $constraint[0] ?? null)));
            if ($given['auto_increment'] ?? false) {
                $this->id = $name;
            }
            if ($given['unique'] ?? false) {
                $this->unique[] = [$name];
            }
        }
        return $this;
    }
    public function addKey($key, bool $primary = false, bool $unique = false, string $keyName = '')
    {
        if ($primary) {
            return $this->addPrimaryKey($key);
        }
        return $unique ? $this->addUniqueKey($key) : $this;
    }
    public function addPrimaryKey($key, string $keyName = '')
    {
        $key = (array) $key;
        if (count($key) === 1) {
            $this->id = $key[0];
        } else {
            $this->unique[] = $key;
        }
        return $this;
    }
    public function addUniqueKey($key, string $keyName = '') { $this->unique[] = (array) $key; return $this; }
    public function addForeignKey($fieldName = '', string $tableName = '', $tableField = '', string $onUpdate = '', string $onDelete = '', string $fkName = '')
    {
        $this->foreign[] = ['column' => is_array($fieldName) ? $fieldName[0] : $fieldName, 'table' => $tableName, 'on' => is_array($tableField) ? $tableField[0] : $tableField, 'delete' => match (strtoupper($onDelete)) { 'CASCADE' => 'cascade', 'SET NULL' => 'set null', default => 'restrict' }];
        return $this;
    }
    public function createTable(string $table, bool $ifNotExists = false, array $attributes = [])
    {
        \TlaPhp\op('declare', $table, $this->columns, $this->id, $this->unique, $this->foreign);
        [$this->columns, $this->id, $this->unique, $this->foreign] = [[], null, [], []];
        return true;
    }
    public function addColumn(string $table, $fields): bool
    {
        $known = \TlaPhp\op('columns', $table);
        $this->addField($fields);
        \TlaPhp\op('declare', $table, $this->columns, $known['id'], $this->unique, []);
        [$this->columns, $this->id, $this->unique, $this->foreign] = [[], null, [], []];
        return true;
    }
}
}

namespace CodeIgniter\I18n {
class Time extends \DateTimeImmutable implements \Stringable
{
    public static function now($timezone = null, ?string $locale = null) { return new static('now'); }
    public static function parse(string $datetime, $timezone = null, ?string $locale = null) { return new static($datetime); }
    public static function createFromTimestamp(int|float $timestamp, $timezone = null, ?string $locale = null): static { return (new static('now'))->setTimestamp((int) $timestamp); }
    private function move(int $by, string $unit): static { return $this->modify(($by < 0 ? '' : '+') . "{$by} {$unit}"); }
    public function addSeconds(int $seconds) { return $this->move($seconds, 'seconds'); }
    public function addMinutes(int $minutes) { return $this->move($minutes, 'minutes'); }
    public function addHours(int $hours) { return $this->move($hours, 'hours'); }
    public function addDays(int $days) { return $this->move($days, 'days'); }
    public function addMonths(int $months) { return $this->move($months, 'months'); }
    public function addYears(int $years) { return $this->move($years, 'years'); }
    public function subMonths(int $months) { return $this->move(-$months, 'months'); }
    public function subYears(int $years) { return $this->move(-$years, 'years'); }
    public function getDay(): string { return (string) (int) $this->format('j'); }
    public function equals($testTime, ?string $timezone = null): bool { return $this->setTimezone('UTC')->format('Y-m-d H:i:s.u') === (is_string($testTime) ? new static($testTime) : $testTime)->setTimezone('UTC')->format('Y-m-d H:i:s.u'); }
    public function subSeconds(int $seconds) { return $this->move(-$seconds, 'seconds'); }
    public function subMinutes(int $minutes) { return $this->move(-$minutes, 'minutes'); }
    public function subHours(int $hours) { return $this->move(-$hours, 'hours'); }
    public function subDays(int $days) { return $this->move(-$days, 'days'); }
    public function isBefore($testTime, ?string $timezone = null): bool { return $this->getTimestamp() < (is_string($testTime) ? new static($testTime) : $testTime)->getTimestamp(); }
    public function isAfter($testTime, ?string $timezone = null): bool { return $this->getTimestamp() > (is_string($testTime) ? new static($testTime) : $testTime)->getTimestamp(); }
    public function setTimezone($timezone): static { return parent::setTimezone($timezone instanceof \DateTimeZone ? $timezone : new \DateTimeZone($timezone)); }
    public function toDateTimeString() { return $this->format('Y-m-d H:i:s'); }
    public function toDateString() { return $this->format('Y-m-d'); }
    public function __toString(): string { return $this->format('Y-m-d H:i:s'); }
}
}

namespace CodeIgniter\Entity {
class Entity implements \JsonSerializable
{
    protected $datamap = [];
    protected $dates = ['created_at', 'updated_at', 'deleted_at'];
    protected $casts = [];
    protected $castHandlers = [];
    protected $attributes = [];
    protected $original = [];

    public function __construct(?array $data = null) { $this->original = $this->attributes; $this->fill($data); }
    public function fill(?array $data = null) { foreach ($data ?? [] as $key => $value) { $this->__set($key, $value); } return $this; }
    public function injectRawData(array $data) { $this->attributes = $data; $this->original = $data; return $this; }
    public function syncOriginal() { $this->original = $this->attributes; return $this; }
    public function hasChanged(?string $key = null): bool { return $key === null ? $this->original !== $this->attributes : ($this->original[$key] ?? null) !== ($this->attributes[$key] ?? null); }
    public function toRawArray(bool $onlyChanged = false, bool $recursive = false): array
    {
        return $onlyChanged ? array_filter($this->attributes, fn ($value, $key) => !array_key_exists($key, $this->original) || $this->original[$key] !== $value, ARRAY_FILTER_USE_BOTH) : $this->attributes;
    }
    public function toArray(bool $onlyChanged = false, bool $cast = true, bool $recursive = false): array
    {
        $values = [];
        foreach (array_keys($this->toRawArray($onlyChanged)) as $key) {
            $name = array_search($key, $this->datamap, true);
            $values[$name === false ? $key : $name] = $cast ? $this->__get($key) : $this->attributes[$key];
        }
        return $values;
    }
    public function jsonSerialize(): array { return $this->toArray(); }
    private static function studly(string $key): string { return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $key))); }

    public static function cast_(mixed $value, string $type): mixed
    {
        if ($type[0] === '?') {
            if ($value === null) {
                return null;
            }
            $type = substr($type, 1);
        }
        return match ($type) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'string' => (string) $value,
            'bool', 'boolean', 'int-bool' => (bool) $value,
            'array' => is_string($value) ? unserialize($value) : (array) $value,
            'json-array' => is_string($value) ? json_decode($value, true) : $value,
            'json' => is_string($value) ? json_decode($value) : $value,
            'datetime' => $value instanceof \DateTimeInterface ? $value : new \CodeIgniter\I18n\Time($value),
            'timestamp' => is_int($value) ? $value : strtotime($value),
            'csv' => explode(',', $value),
            default => \TlaPhp\unsupported("The cast {$type} is not modelled"),
        };
    }
    public function __get(string $key)
    {
        $column = $this->datamap[$key] ?? $key;
        $value = $this->attributes[$column] ?? null;
        $method = 'get' . self::studly($column);
        if (method_exists($this, $method)) {
            $value = $this->{$method}();
        } elseif (in_array($column, $this->dates, true) && $value !== null && !$value instanceof \DateTimeInterface) {
            $value = new \CodeIgniter\I18n\Time((string) $value);
        } elseif (isset($this->casts[$column])) {
            $value = self::cast_($value, $this->casts[$column]);
        }
        return $value;
    }
    /** A date is held as a Time; a cast writes json as text; then the setter, if there is one. */
    public function __set(string $key, $value = null)
    {
        $column = $this->datamap[$key] ?? $key;
        if (in_array($column, $this->dates, true)) {
            $value = match (true) {
                $value instanceof \CodeIgniter\I18n\Time || $value === null => $value,
                $value instanceof \DateTimeInterface => new \CodeIgniter\I18n\Time($value->format('Y-m-d H:i:s.u'), $value->getTimezone()->getName()),
                is_numeric($value) => \CodeIgniter\I18n\Time::createFromTimestamp((int) $value),
                is_string($value) => \CodeIgniter\I18n\Time::parse($value),
                default => $value,
            };
        }
        $cast = $this->casts[$column] ?? '';
        if (in_array(ltrim($cast, '?'), ['json', 'json-array'], true) && !($value === null && str_starts_with($cast, '?'))) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $method = 'set' . self::studly($column);
        if (method_exists($this, $method)) {
            $this->{$method}($value);
            return;
        }
        $this->attributes[$column] = $value;
    }
    public function __isset(string $key): bool { return isset($this->attributes[$this->datamap[$key] ?? $key]); }
    public function __unset(string $key): void { unset($this->attributes[$this->datamap[$key] ?? $key]); }
}
}

namespace CodeIgniter\Config {
class BaseConfig {}
class BaseService
{
    protected static function getSharedInstance(string $key, ...$params) { return service($key, ...$params); }
    /** Services of the application's Config\Services come first. */
    public static function find_(string $name, array $params): ?object
    {
        if (method_exists('Config\\Services', $name) && \TlaPhp\declared_in('Config\\Services', $name)) {
            if ($params !== []) {
                return \Config\Services::{$name}(...$params);
            }
            $container = \TlaPhp\Php\Container::get();
            if (!$container->has("service:{$name}")) {
                $container->instance("service:{$name}", \Config\Services::{$name}(false));
            }
            return $container->make("service:{$name}");
        }
        $class = match (strtolower($name)) {
            'cache' => \CodeIgniter\Cache\ModelledCache::class,
            'request' => \CodeIgniter\HTTP\IncomingRequest::class,
            'response' => \CodeIgniter\HTTP\Response::class,
            'logger' => \Psr\Log\NullLogger::class,
            default => \TlaPhp\unsupported("service('{$name}') is not modelled: scenarios can give what stands for it"),
        };
        if ($params === [false]) {
            return new $class();
        }
        if ($params !== []) {
            \TlaPhp\unsupported("service('{$name}') with these arguments is not modelled");
        }
        return \CodeIgniter\ModelledApplication::shared($class);
    }
    public static function __callStatic(string $name, array $arguments) { return self::find_($name, $arguments); }
}
}

namespace CodeIgniter\Cache {
interface CacheInterface { const MODELLED_BY = ModelledCache::class; }
class ModelledCache implements CacheInterface
{
    const IS_SHARED = true;
    const NOT_MODELLED = ['deleteMatching', 'getCacheInfo', 'getMetaData'];
    /** BaseHandler::validateKey(), with the reserved characters of Config\Cache or the default ones; and only the file handler is modelled. */
    private static function key(string $key): string
    {
        $config = class_exists('Config\\Cache') ? \CodeIgniter\ModelledApplication::shared('Config\\Cache') : null;
        if (($config->handler ?? 'file') !== 'file') {
            \TlaPhp\unsupported("The cache handler {$config->handler} is not modelled");
        }
        if ($key === '') {
            throw new \CodeIgniter\Exceptions\InvalidArgumentException('Cache key cannot be empty.');
        }
        $reserved = $config->reservedCharacters ?? '{}()/\\@:';
        if ($reserved !== '' && strpbrk($key, $reserved) !== false) {
            throw new \CodeIgniter\Exceptions\InvalidArgumentException('Cache key contains reserved characters ' . $reserved);
        }
        return $key;
    }
    /** What FileHandler::getItem() reads: the value and the ttl it was saved with. */
    private function item_(string $key): array|false { $kept = \TlaPhp\op('cache_get', self::key($key)); return $kept === null ? false : \TlaPhp\thaw($kept); }
    public function get(string $key) { $item = $this->item_($key); return is_array($item) ? $item['data'] : null; }
    public function save(string $key, $value, int $ttl = 60) { return \TlaPhp\op('cache_put', self::key($key), \TlaPhp\freeze(['data' => $value, 'ttl' => $ttl]), $ttl === 0 ? null : $ttl); }
    public function delete(string $key) { return \TlaPhp\op('cache_forget', self::key($key)); }
    /** It saves again with the ttl it had: the time starts again. */
    public function increment(string $key, int $offset = 1)
    {
        $item = $this->item_($key);
        ['data' => $value, 'ttl' => $ttl] = $item === false ? ['data' => 0, 'ttl' => 60] : $item;
        if (!is_int($value)) {
            return false;
        }
        $value += $offset;
        return $this->save($key, $value, $ttl) ? $value : false;
    }
    public function decrement(string $key, int $offset = 1) { return $this->increment($key, -$offset); }
    /** Reads, computes and writes in separate steps, as CodeIgniter does. */
    public function remember(string $key, int $ttl, \Closure $callback): mixed
    {
        $value = $this->get($key);
        if ($value !== null) {
            return $value;
        }
        $this->save($key, $value = $callback(), $ttl);
        return $value;
    }
}
}

namespace CodeIgniter\HTTP {
interface RequestInterface { const MODELLED_BY = IncomingRequest::class; }
interface ResponseInterface { const MODELLED_BY = Response::class; const HTTP_OK = 200; const HTTP_CREATED = 201; const HTTP_NO_CONTENT = 204; const HTTP_BAD_REQUEST = 400; const HTTP_NOT_FOUND = 404; const HTTP_CONFLICT = 409; const HTTP_UNPROCESSABLE_ENTITY = 422; }
/** Scenarios fill it with setGlobal('post', [...]) or setBody('{...}'). */
class IncomingRequest implements RequestInterface
{
    const IS_SHARED = true;
    private array $globals = ['get' => [], 'post' => []];
    private array $headers = [];
    private ?string $body = null;
    private string $method = 'GET';
    public function setGlobal(string $name, $value) { $this->globals[$name] = $value; return $this; }
    public function setBody($data) { $this->body = $data; return $this; }
    public function getBody() { return $this->body; }
    public function setHeader(string $name, $value) { $this->headers[strtolower($name)] = (string) $value; return $this; }
    public function getHeaderLine(string $name): string { return $this->headers[strtolower($name)] ?? ''; }
    public function withMethod($method) { $copy = clone $this; $copy->method = $method; return $copy; }
    public function getMethod(): string { return $this->method; }
    private static function pick(array $values, $index) { return match (true) { $index === null => $values, is_array($index) => array_intersect_key($values, array_flip($index)) + array_fill_keys($index, null), default => $values[$index] ?? null }; }
    public function getGet($index = null, $filter = null, $flags = null) { return self::pick($this->globals['get'], $index); }
    public function getPost($index = null, $filter = null, $flags = null) { return self::pick($this->globals['post'], $index); }
    public function getPostGet($index = null) { return $this->getPost($index) ?? $this->getGet($index); }
    /** Reads $_REQUEST, or the JSON body when the Content-Type says so. */
    public function getVar($index = null, $filter = null, $flags = null)
    {
        if (str_contains($this->getHeaderLine('Content-Type'), 'application/json') && $this->body !== null) {
            return $this->getJsonVar($index, false, $filter, $flags);
        }
        return self::pick($this->globals['request'] ?? [], $index);
    }
    public function getJSON(bool $assoc = false, int $depth = 512, int $options = 0)
    {
        if ($this->body === null) {
            return null;
        }
        $result = json_decode($this->body, $assoc, $depth, $options);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exceptions\HTTPException('Failed to parse JSON string. Error: ' . json_last_error_msg());
        }
        return $result;
    }
    public function getJsonVar($index = null, bool $assoc = false, ?int $filter = null, $flags = null)
    {
        $data = $this->getJSON(true);
        if (!is_array($data)) {
            return null;
        }
        if ($filter !== null || $flags !== null) {
            \TlaPhp\unsupported('getJsonVar() with a filter is not modelled');
        }
        if (is_string($index)) {
            foreach (explode('.', $index) as $key) {
                $data = is_array($data) && array_key_exists($key, $data) ? $data[$key] : null;
            }
        } elseif (is_array($index)) {
            $data = array_combine($index, array_map(fn ($key) => $data[$key] ?? null, $index));
        }
        if ($data === null || $assoc) {
            return $data;
        }
        return json_decode(json_encode($data));
    }
    public function getIPAddress(): string { return '127.0.0.1'; }
}
class Response implements ResponseInterface
{
    const IS_SHARED = true;
    private int $status = 200;
    private ?string $body = null;
    private array $headers = [];
    const REASONS = [200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content', 301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict', 410 => 'Gone', 422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 503 => 'Service Unavailable'];
    public function getReasonPhrase(): string { return self::REASONS[$this->status] ?? \TlaPhp\unsupported("The reason phrase of {$this->status} is not modelled"); }
    public function setHeader(string $name, $value) { $this->headers[strtolower($name)] = (string) $value; return $this; }
    public function setContentType(string $mime, string $charset = 'UTF-8') { return $this->setHeader('Content-Type', str_contains($mime, 'charset=') || $charset === '' ? $mime : $mime . '; charset=' . $charset); }
    /** A new response has the headers of the framework's defaults, which are not modelled: only those set here are known. */
    public function getHeaderLine(string $name): string { return $this->headers[strtolower($name)] ?? \TlaPhp\unsupported("The header {$name} was not set here and the defaults of the framework are not modelled"); }
    public function setStatusCode(int $code, string $reason = '')
    {
        if ($code < 100 || $code > 599) {
            throw new Exceptions\HTTPException("{$code} is not a valid HTTP return status code");
        }
        $this->status = $code;
        return $this;
    }
    public function getStatusCode(): int { return $this->status; }
    public function setJSON($body, bool $unencoded = false) { $this->body = is_string($body) ? $body : json_encode($body); return $this->setContentType('application/json'); }
    public function getJSON() { return $this->body; }
    public function setBody($data) { $this->body = $data === null ? null : (string) $data; return $this; }
    public function getBody() { return $this->body; }
}
}
namespace CodeIgniter\HTTP\Exceptions {
class HTTPException extends \CodeIgniter\Exceptions\FrameworkException {}
}
namespace CodeIgniter {
class Controller
{
    const NOT_MODELLED = ['validate', 'validateData', 'forceHTTPS', 'cachePage'];
    protected $helpers = [];
    protected $request;
    protected $response;
    protected $logger;
    public function initController($request, $response, $logger) { [$this->request, $this->response, $this->logger] = [$request, $response, $logger]; helper($this->helpers); }
}
}
namespace CodeIgniter\API {
/** ResponseTrait for the format json: a body without data is null, and respond(null) alone is a 404. */
trait ResponseTrait
{
    protected $codes = ['created' => 201, 'deleted' => 200, 'updated' => 200, 'no_content' => 204, 'invalid_data' => 400, 'unauthorized' => 401, 'forbidden' => 403, 'resource_not_found' => 404, 'resource_exists' => 409, 'resource_gone' => 410, 'too_many_requests' => 429, 'server_error' => 500];
    protected function respond($data = null, ?int $status = null, string $message = '')
    {
        if (($this->format ?? 'json') !== 'json') {
            \TlaPhp\unsupported('A response format other than json is not modelled');
        }
        if ($data === null && $status === null) {
            $status = 404;
            $output = null;
        } elseif ($data === null && is_numeric($status)) {
            $output = null;
        } else {
            $status ??= 200;
            $output = json_encode($data);
        }
        return $output === null ? $this->response->setBody($output)->setStatusCode($status, $message) : $this->response->setJSON($output)->setStatusCode($status, $message);
    }
    protected function fail($messages, int $status = 400, ?string $code = null, string $customMessage = '') { return $this->respond(['status' => $status, 'error' => $code ?? $status, 'messages' => is_array($messages) ? $messages : ['error' => $messages]], $status, $customMessage); }
    protected function respondCreated($data = null, string $message = '') { return $this->respond($data, $this->codes['created'], $message); }
    protected function respondDeleted($data = null, string $message = '') { return $this->respond($data, $this->codes['deleted'], $message); }
    protected function respondUpdated($data = null, string $message = '') { return $this->respond($data, $this->codes['updated'], $message); }
    protected function respondNoContent(string $message = 'No Content') { return $this->respond(null, $this->codes['no_content'], $message); }
    protected function failUnauthorized(string $description = 'Unauthorized', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['unauthorized'], $code, $message); }
    protected function failForbidden(string $description = 'Forbidden', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['forbidden'], $code, $message); }
    protected function failNotFound(string $description = 'Not Found', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['resource_not_found'], $code, $message); }
    protected function failValidationErrors($errors, ?string $code = null, string $message = '') { return $this->fail($errors, $this->codes['invalid_data'], $code, $message); }
    protected function failResourceExists(string $description = 'Conflict', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['resource_exists'], $code, $message); }
    protected function failResourceGone(string $description = 'Gone', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['resource_gone'], $code, $message); }
    protected function failTooManyRequests(string $description = 'Too Many Requests', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['too_many_requests'], $code, $message); }
    protected function failServerError(string $description = 'Internal Server Error', ?string $code = null, string $message = '') { return $this->fail($description, $this->codes['server_error'], $code, $message); }
}
}
namespace CodeIgniter\RESTful {
class ResourceController extends \CodeIgniter\Controller
{
    use \CodeIgniter\API\ResponseTrait;
    protected $modelName;
    protected $model;
    protected $format = 'json';
    public function initController($request, $response, $logger) { parent::initController($request, $response, $logger); $this->setModel($this->modelName); }
    public function setModel($which = null)
    {
        if ($which !== null) {
            $this->model = is_object($which) ? $which : null;
            $this->modelName = is_object($which) ? null : $which;
        }
        if ($this->model === null && $this->modelName !== null && class_exists($this->modelName)) {
            $this->model = model($this->modelName);
        }
        if ($this->model !== null && ($this->modelName === null || $this->modelName === '')) {
            $this->modelName = $this->model::class;
        }
        return $this;
    }
}
}
