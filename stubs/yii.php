<?php

declare(strict_types=1);

// What Yii 2 and Yii 3 have in common: the array format of conditions, the parts of a query,
// relations, column definitions and transactions. Parts follow the code of both: see THIRD-PARTY.md.
// This file is read, never executed.

namespace TlaPhp\Yii {

/** What has a meaning of its own inside a statement. */
interface Node { public function node_(array $parameters = []): ?array; }

/** The names and conditions of Yii: `['status' => 1]`, `['>=', 'id', 10]`, `['or', ..., ...]`. */
final class Condition
{
    /** `{{%order}}` and `[[id]]` without their marks. The table prefix is empty. */
    public static function clean(string $sql): string { return preg_replace(['/\{\{%?([\w.]+)%?\}\}/', '/\[\[([\w.*]+)\]\]/'], '$1', $sql); }
    public static function plain(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => (int) $value,
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            is_array($value) => json_encode($value),
            is_object($value) => (string) $value,
            default => $value,
        };
    }
    /** A value inside a statement. */
    public static function value(mixed $value, array $parameters = []): array
    {
        return match (true) {
            $value instanceof Node => $value->node_($parameters),
            $value instanceof BaseQuery => ['sub', $value->statement_()],
            default => ['val', self::plain($value)],
        };
    }
    private static function column(mixed $column, array $parameters): array { return is_string($column) ? self::parse($column, $parameters) : self::value($column, $parameters); }
    public static function parse(string $sql, array $parameters): array { return \TlaPhp\Php\Db::parse(self::clean($sql), array_map(self::plain(...), $parameters)); }

    public static function build(mixed $condition, array $parameters = []): ?array
    {
        if ($condition === null || $condition === '' || $condition === []) {
            return null;
        }
        if ($condition instanceof Node) {
            return $condition->node_($parameters);
        }
        if (is_string($condition)) {
            return self::parse($condition, $parameters);
        }
        if (!is_array($condition)) {
            \TlaPhp\unsupported('This condition is not modelled');
        }
        if (!array_key_exists(0, $condition)) {
            $tests = [];
            foreach ($condition as $column => $value) {
                $tests[] = is_array($value) || $value instanceof BaseQuery ? self::among($column, $value, $parameters) : ($value === null ? ['null', self::column($column, $parameters)] : ['op', '=', self::column($column, $parameters), self::value($value, $parameters)]);
            }
            return \TlaPhp\Php\Db::join('and', $tests);
        }
        $operator = strtolower((string) array_shift($condition));
        $condition = array_values($condition);
        $not = fn (?array $test) => $test === null ? null : ['not', $test];
        switch ($operator) {
            case 'and':
            case 'or':
                return \TlaPhp\Php\Db::join($operator, array_map(fn ($one) => self::build($one, $parameters), $condition));
            case 'not':
                return $not(self::build($condition[0], $parameters));
            case 'in':
                return self::among($condition[0], $condition[1], $parameters);
            case 'not in':
                return is_array($condition[1]) && $condition[1] === [] ? null : $not(self::among($condition[0], $condition[1], $parameters));
            case 'between':
            case 'not between':
                $column = self::column($condition[0], $parameters);
                $test = ['and', ['op', '>=', $column, self::value($condition[1], $parameters)], ['op', '<=', $column, self::value($condition[2], $parameters)]];
                return $operator === 'between' ? $test : ['not', $test];
            case 'like':
            case 'not like':
            case 'or like':
            case 'or not like':
                return self::like($operator, $condition, $parameters);
            case 'exists':
                return ['exists', $condition[0]->statement_()];
            case 'not exists':
                return ['not', ['exists', $condition[0]->statement_()]];
            case '=': case '<': case '>': case '<=': case '>=': case '<>': case '!=':
                return ['op', $operator === '!=' ? '<>' : $operator, self::column($condition[0], $parameters), self::value($condition[1], $parameters)];
        }
        \TlaPhp\unsupported("The condition operator {$operator} is not modelled");
    }
    private static function among(mixed $column, mixed $values, array $parameters): array
    {
        if (is_array($column)) {
            \TlaPhp\unsupported('IN with several columns is not modelled');
        }
        $column = self::column($column, $parameters);
        if ($values instanceof BaseQuery) {
            return ['in', $column, $values->statement_()];
        }
        $values = is_array($values) ? array_values($values) : (is_iterable($values) ? iterator_to_array($values, false) : [$values]);
        $some = array_values(array_filter($values, fn ($value) => $value !== null));
        $test = $some === [] ? null : ['in', $column, array_map(fn ($value) => self::value($value, $parameters), $some)];
        return \TlaPhp\Php\Db::join('or', [$test, count($some) < count($values) ? ['null', $column] : null]) ?? ['op', '=', ['val', 0], ['val', 1]];
    }
    private static function like(string $operator, array $condition, array $parameters): ?array
    {
        if (array_key_exists(2, $condition) && $condition[2] !== false) {
            \TlaPhp\unsupported('The escaping of LIKE is not modelled');
        }
        $isWhole = array_key_exists(2, $condition);
        $tests = [];
        foreach (is_array($condition[1]) ? $condition[1] : [$condition[1]] as $value) {
            $test = ['like', self::column($condition[0], $parameters), $value instanceof Node ? $value->node_($parameters) : ['val', $isWhole ? $value : '%' . strtr((string) $value, ['\\' => '\\\\', '%' => '\%', '_' => '\_']) . '%']];
            $tests[] = str_contains($operator, 'not') ? ['not', $test] : $test;
        }
        return \TlaPhp\Php\Db::join(str_starts_with($operator, 'or') ? 'or' : 'and', $tests) ?? (str_contains($operator, 'not') ? null : ['op', '=', ['val', 0], ['val', 1]]);
    }
    /** Whether filterWhere() leaves out the value. */
    private static function isEmpty(mixed $value): bool { return $value === null || $value === [] || (is_string($value) && trim($value) === ''); }
    public static function filter(mixed $condition): mixed
    {
        if (!is_array($condition)) {
            return $condition;
        }
        if (!isset($condition[0])) {
            return array_filter($condition, fn ($value) => !self::isEmpty($value));
        }
        $operator = array_shift($condition);
        if (in_array(strtolower($operator), ['and', 'or', 'not'], true)) {
            $condition = array_values(array_filter(array_map(self::filter(...), $condition), fn ($one) => !self::isEmpty($one)));
            return $condition === [] ? [] : [$operator, ...$condition];
        }
        foreach (array_slice($condition, 1) as $value) {
            if (self::isEmpty($value)) {
                return [];
            }
        }
        return [$operator, ...$condition];
    }
}

/** The parts of a query, as both versions write them. */
abstract class BaseQuery
{
    private array $select_ = [];
    private bool $isDistinct_ = false;
    /** @var array{string, string}|null */
    protected ?array $from_ = null;
    protected array $joins_ = [];
    protected mixed $where_ = null;
    private array $group_ = [];
    private mixed $having_ = null;
    private array $order_ = [];
    private mixed $limit_ = null;
    private mixed $offset_ = null;
    private ?string $lock_ = null;
    private array $parameters_ = [];
    protected mixed $indexBy_ = null;

    private static function columns(mixed $columns): array
    {
        $made = [];
        foreach (is_string($columns) ? [$columns] : (is_array($columns) ? $columns : [$columns]) as $alias => $column) {
            if ($column instanceof Node || $column instanceof BaseQuery) {
                $made[] = [Condition::value($column), is_string($alias) ? $alias : null];
            } elseif (is_string($alias)) {
                $made[] = [Condition::parse((string) $column, []), $alias];
            } else {
                $made = [...$made, ...\TlaPhp\sql('columns', Condition::clean((string) $column), [])];
            }
        }
        return $made;
    }
    public function select($columns, ?string $option = null): static { $this->select_ = self::columns($columns); return $this; }
    public function addSelect($columns): static { $this->select_ = [...($this->select_ === [] ? [[['*'], null]] : $this->select_), ...self::columns($columns)]; return $this; }
    public function distinct($value = true): static { $this->isDistinct_ = $value; return $this; }
    /** @return array{string, string} */
    protected static function table_(mixed $table): array
    {
        if (is_array($table) && count($table) !== 1) {
            \TlaPhp\unsupported('Selecting from several tables is not modelled: use a join');
        }
        [$alias, $name] = is_array($table) ? [array_key_first($table), reset($table)] : [0, $table];
        if (!is_string($name)) {
            \TlaPhp\unsupported('Selecting from a query is not modelled');
        }
        $parts = preg_split('/\s+(?:as\s+)?/i', trim(Condition::clean($name)));
        return [$parts[0], is_string($alias) ? Condition::clean($alias) : ($parts[1] ?? $parts[0])];
    }
    public function from($tables): static { $this->from_ = self::table_($tables); return $this; }
    private function link(string $type, mixed $table, mixed $on, array $parameters): static { $this->joins_[] = [$type, self::table_($table), $on]; return $this->addParams($parameters); }
    public function join(string $type, $table, $on = '', array $params = []): static { return match (strtoupper($type)) { 'INNER JOIN', 'JOIN' => $this->link('inner', $table, $on, $params), 'LEFT JOIN' => $this->link('left', $table, $on, $params), 'RIGHT JOIN' => $this->link('right', $table, $on, $params), default => \TlaPhp\unsupported("{$type} is not modelled") }; }
    public function innerJoin($table, $on = '', array $params = []): static { return $this->link('inner', $table, $on, $params); }
    public function leftJoin($table, $on = '', array $params = []): static { return $this->link('left', $table, $on, $params); }
    public function rightJoin($table, $on = '', array $params = []): static { return $this->link('right', $table, $on, $params); }
    protected function setWhere_(mixed $condition, array $parameters): static { $this->where_ = $condition; return $this->addParams($parameters); }
    private static function also(string $operator, mixed $old, mixed $new): mixed { return in_array($old, [null, '', []], true) ? $new : [$operator, $old, $new]; }
    public function andWhere($condition, array $params = []): static { $this->where_ = self::also('and', $this->where_, $condition); return $this->addParams($params); }
    public function orWhere($condition, array $params = []): static { $this->where_ = self::also('or', $this->where_, $condition); return $this->addParams($params); }
    public function filterWhere(array $condition): static { $condition = Condition::filter($condition); return $condition === [] ? $this : $this->setWhere_($condition, []); }
    public function andFilterWhere(array $condition): static { $condition = Condition::filter($condition); return $condition === [] ? $this : $this->andWhere($condition); }
    public function orFilterWhere(array $condition): static { $condition = Condition::filter($condition); return $condition === [] ? $this : $this->orWhere($condition); }
    public function andFilterCompare($name, $value, $defaultOperator = '=')
    {
        $isGiven = preg_match('/^(<>|>=|>|<=|<|=)/', (string) $value, $match) === 1;
        return $this->andFilterWhere([$isGiven ? $match[1] : $defaultOperator, $name, $isGiven ? substr($value, strlen($match[1])) : $value]);
    }
    private static function names(mixed $columns): array { return array_map(fn ($column) => $column instanceof Node ? $column->node_() : Condition::parse(trim($column), []), is_string($columns) ? explode(',', $columns) : (is_array($columns) ? array_values($columns) : [$columns])); }
    public function groupBy($columns): static { $this->group_ = self::names($columns); return $this; }
    public function addGroupBy($columns): static { $this->group_ = [...$this->group_, ...self::names($columns)]; return $this; }
    public function having($condition, array $params = []): static { $this->having_ = $condition; return $this->addParams($params); }
    public function andHaving($condition, array $params = []): static { $this->having_ = self::also('and', $this->having_, $condition); return $this->addParams($params); }
    private static function orders(mixed $columns): array
    {
        $made = [];
        foreach (is_array($columns) ? $columns : [$columns] as $column => $direction) {
            $made = [...$made, ...match (true) {
                $direction instanceof Node => [[$direction->node_(), 'asc']],
                is_int($column) => \TlaPhp\sql('order', Condition::clean($direction), []),
                default => [[Condition::parse($column, []), $direction === SORT_DESC || (is_string($direction) && strtoupper($direction) === 'DESC') ? 'desc' : 'asc']],
            }];
        }
        return $made;
    }
    public function orderBy($columns): static { $this->order_ = self::orders($columns); return $this; }
    public function addOrderBy($columns): static { $this->order_ = [...$this->order_, ...self::orders($columns)]; return $this; }
    public function limit($limit): static { $this->limit_ = $limit; return $this; }
    public function offset($offset): static { $this->offset_ = $offset; return $this; }
    public function indexBy($column): static { $this->indexBy_ = $column; return $this; }
    public function params(array $params): static { $this->parameters_ = $params; return $this; }
    public function addParams(array $params): static { $this->parameters_ = [...$this->parameters_, ...$params]; return $this; }
    protected function setLock_(?string $lock): static { $this->lock_ = $lock; return $this; }

    /** The statement; $parts replaces some of its parts. */
    public function statement_(array $parts = []): array
    {
        $parameters = $this->parameters_;
        if ($this->from_ === null) {
            \TlaPhp\unsupported('A query without a table is not modelled');
        }
        return \TlaPhp\Php\Db::select($this->from_[0], $this->from_[1], $parts + [
            'distinct' => $this->isDistinct_, 'columns' => $this->select_ === [] ? [[$this->joins_ === [] ? ['*'] : ['*', $this->defaultStar_()], null]] : $this->select_,
            'joins' => array_map(fn ($join) => [$join[0], $join[1], Condition::build($join[2], $parameters)], $this->joins_), 'where' => Condition::build($this->where_, $parameters), 'group' => $this->group_,
            'having' => Condition::build($this->having_, $parameters), 'order' => $this->order_, 'limit' => $this->limit_ === null || $this->limit_ < 0 ? null : \TlaPhp\Php\Db::count($this->limit_), 'offset' => $this->offset_ === null || $this->offset_ < 1 ? null : \TlaPhp\Php\Db::count($this->offset_), 'lock' => $this->lock_,
        ]);
    }
    /** `*` of a query with joins has every column; that of records only their own. */
    protected function defaultStar_(): ?string { return null; }

    /** @return list<array<string, mixed>> */
    protected function rows_(object $db, array $parts = []): array { return $db->run_($this->statement_($parts)); }
    protected function first_(object $db, array $parts = []): mixed { $rows = $this->rows_($db, $parts); return $rows === [] ? false : reset($rows[0]); }
    /** COUNT(*) and the like, over what the query gives when it has groups. */
    protected function aggregate_(object $db, string $function, string $of): mixed
    {
        $argument = $of === '*' ? ['*'] : Condition::parse($of, []);
        if ($this->group_ !== [] || $this->having_ !== null || $this->isDistinct_) {
            return reset($db->run_(\TlaPhp\Php\Db::select($this->statement_(), 'c', ['columns' => [[['fn', $function, [$argument], false], null]]]))[0]);
        }
        return $this->first_($db, ['distinct' => false, 'columns' => [[['fn', $function, [$argument], false], null]], 'order' => [], 'limit' => null, 'offset' => null]);
    }
    protected function exists_(object $db): bool { return $this->rows_($db, ['columns' => [[['val', 1], null]], 'order' => [], 'limit' => ['val', 1]]) !== []; }
    protected function index_(array $items): array
    {
        if ($this->indexBy_ === null) {
            return $items;
        }
        $made = [];
        foreach ($items as $item) {
            $made[is_string($this->indexBy_) ? (is_array($item) ? $item[$this->indexBy_] : $item->{$this->indexBy_}) : ($this->indexBy_)($item)] = $item;
        }
        return $made;
    }
}

/** A query for records, with their relations. */
abstract class BaseActiveQuery extends BaseQuery
{
    protected bool $isArray_ = false;
    private array $with_ = [];
    private array $joinWith_ = [];
    protected array $link_ = [];
    protected bool $isMultiple_ = false;
    protected ?object $owner_ = null;
    /** @var BaseActiveQuery|array{string, BaseActiveQuery}|null */
    private mixed $via_ = null;
    private mixed $on_ = null;
    private ?string $inverse_ = null;

    // What each version says about its records.

    abstract protected function make_(array $row): object;
    abstract protected function sample_(): object;
    abstract protected function tableName_(): string;
    abstract protected function key_(): ?string;
    abstract protected function db_(): object;
    abstract protected function relationOf_(object $record, string $name): BaseActiveQuery;
    abstract protected function newQuery_(): BaseActiveQuery;
    abstract protected static function read_(object $record, string $column): mixed;
    abstract protected static function relate_(object $record, string $name, mixed $related): void;
    /** What was already loaded, or null. */
    abstract protected static function related_(object $record, string $name): mixed;

    public function relation_(array $link, bool $isMultiple, ?object $owner): static { [$this->link_, $this->isMultiple_, $this->owner_] = [$link, $isMultiple, $owner]; return $this; }
    public function detach_(): static { $this->owner_ = null; return $this; }
    public function getLink_(): array { return $this->link_; }
    public function isMultiple_(): bool { return $this->isMultiple_; }
    public function getVia_(): mixed { return $this->via_; }
    public function asArray($value = true): static { $this->isArray_ = $value; return $this; }
    public function alias(string $alias): static { $this->from_ = [$this->from_[0] ?? $this->tableName_(), $alias]; return $this; }
    public function onCondition($condition, array $params = []): static { $this->on_ = $condition; return $this->addParams($params); }
    public function andOnCondition($condition, array $params = []): static { $this->on_ = $this->on_ === null ? $condition : ['and', $this->on_, $condition]; return $this->addParams($params); }
    public function inverseOf(string $relationName): static { $this->inverse_ = $relationName; return $this; }
    public function with(...$with): static { $this->with_ = [...$this->with_, ...self::paths(isset($with[0]) && is_array($with[0]) ? $with[0] : $with)]; return $this; }
    private static function paths(array $with): array { $made = []; foreach ($with as $name => $value) { if (is_int($name)) { $made[$value] = null; } else { $made[$name] = $value; } } return $made; }
    public function via(string $relationName, ?callable $callable = null): static
    {
        $query = $this->relationOf_($this->owner_, $relationName);
        if ($callable !== null) {
            $callable($query);
        }
        $this->via_ = [$relationName, $query];
        return $this;
    }
    public function viaTable(string $tableName, array $link, ?callable $callable = null): static
    {
        $query = $this->newQuery_()->from($tableName)->asArray()->relation_($link, true, null);
        if ($callable !== null) {
            $callable($query);
        }
        $this->via_ = $query;
        return $this;
    }

    // Joins with relations

    public function joinWith($with, $eagerLoading = true, $joinType = 'LEFT JOIN'): static { $this->joinWith_[] = [self::paths((array) $with), $eagerLoading, $joinType]; return $this; }
    public function innerJoinWith($with, $eagerLoading = true): static { return $this->joinWith($with, $eagerLoading, 'INNER JOIN'); }
    private function applyJoins(): void
    {
        [$waiting, $this->joinWith_] = [$this->joinWith_, []];
        $done = [];
        foreach ($waiting as [$paths, $isEager, $type]) {
            foreach ($paths as $path => $change) {
                $record = $this->sample_();
                $query = $this;
                $names = explode('.', preg_replace('/\s+(?:as\s+)?\w+$/i', '', $path));
                $alias = preg_match('/\s+(?:as\s+)?(\w+)$/i', $path, $match) === 1 ? $match[1] : null;
                $at = '';
                foreach ($names as $index => $name) {
                    $at .= ($at === '' ? '' : '.') . $name;
                    if (!isset($done[$at])) {
                        $relation = $this->relationOf_($record, $name)->detach_();
                        if ($index === count($names) - 1) {
                            if ($alias !== null) {
                                $relation->alias($alias);
                            }
                            if ($change !== null) {
                                $change($relation);
                            }
                        }
                        $this->joinTo($query, $relation, $type);
                        $done[$at] = $relation;
                    }
                    $query = $done[$at];
                    $record = $query->sample_();
                }
                if ($isEager === true || (is_array($isEager) && in_array(implode('.', $names), $isEager, true))) {
                    $this->with_[implode('.', $names)] = $change;
                }
            }
        }
    }
    private function joinTo(BaseActiveQuery $parent, BaseActiveQuery $child, string $type): void
    {
        $link = fn (string $table, string $other, array $columns) => array_map(fn ($own, $theirs) => "{$table}.{$own} = {$other}.{$theirs}", array_keys($columns), $columns);
        $source = $parent->from_[1] ?? $parent->tableName_();
        $child->from_ ??= [$child->tableName_(), $child->tableName_()];
        if ($child->via_ !== null) {
            $via = is_array($child->via_) ? $child->via_[1]->detach_() : $child->via_;
            $this->joinTo($parent, $via, $type);
            $source = $via->from_[1];
        }
        $this->join($type, [$child->from_[1] => $child->from_[0]], ['and', ...$link($child->from_[1], $source, $child->link_), $child->on_]);
        $child->applyJoins();
        $this->joins_ = [...$this->joins_, ...$child->joins_];
        if (!in_array($child->where_, [null, '', []], true)) {
            $this->andWhere(Fixed::of($child->statement_()['where']));
        }
    }
    protected function defaultStar_(): ?string { return $this->from_[1]; }

    // Running

    /** Conditions for the records whose relation this is. */
    private function filterBy(array $owners): void
    {
        $prefix = $this->joins_ === [] && $this->joinWith_ === [] ? '' : ($this->from_[1] . '.');
        if (count($this->link_) !== 1) {
            \TlaPhp\unsupported('A relation by several columns is not modelled');
        }
        $column = array_key_first($this->link_);
        $values = [];
        foreach ($owners as $owner) {
            $value = is_array($owner) ? $owner[$this->link_[$column]] : static::read_($owner, $this->link_[$column]);
            if ($value !== null) {
                $values[] = $value;
            }
        }
        $values = array_values(array_unique($values));
        $this->andWhere($values === [] ? '0 = 1' : ["{$prefix}{$column}" => count($values) === 1 ? $values[0] : $values]);
        if ($this->on_ !== null) {
            $this->andWhere($this->on_);
        }
    }
    /** The rows between the records and what they are related to, read in a query of their own. */
    private function through(array $owners): array
    {
        if (is_array($this->via_)) {
            [$name, $query] = $this->via_;
            if (count($owners) === 1 && static::related_($owners[0], $name) !== null) {
                $found = static::related_($owners[0], $name);
                return is_array($found) ? array_values($found) : [$found];
            }
            $query = (clone $query)->detach_();
            $found = $query->related($owners);
            return $found;
        }
        $query = clone $this->via_;
        $query->filterBy($owners);
        return $query->rows_($this->db_());
    }
    /** @return list<object|array> of several owners */
    private function related(array $owners): array
    {
        $this->from_ ??= [$this->tableName_(), $this->tableName_()];
        $this->filterBy($this->via_ === null ? $owners : $this->through($owners));
        return $this->find_();
    }
    private function prepare(): void
    {
        $this->from_ ??= [$this->tableName_(), $this->tableName_()];
        $hasJoins = $this->joinWith_ !== [];
        if ($this->owner_ !== null) {
            $owners = $this->via_ === null ? [$this->owner_] : $this->through([$this->owner_]);
            $this->filterBy($owners);
            $this->owner_ = null;
        }
        if ($hasJoins) {
            $this->applyJoins();
        }
    }
    /** @return list<object|array<string, mixed>> */
    protected function find_(array $parts = []): array
    {
        $query = clone $this;
        $query->prepare();
        $rows = $query->rows_($this->db_(), $parts);
        $key = $query->key_();
        if ($query->joins_ !== [] && $query->indexBy_ === null && $key !== null) {
            $seen = [];
            $rows = array_values(array_filter($rows, function ($row) use (&$seen, $key) {
                $isNew = !isset($row[$key]) || !isset($seen[$row[$key]]);
                $seen[$row[$key] ?? ''] = true;
                return $isNew;
            }));
        }
        $found = $this->isArray_ ? $rows : array_map($this->make_(...), $rows);
        return $query->with_ === [] || $found === [] ? $found : $query->load_($found, $query->with_);
    }
    /** Reads the relations of many records with one query for each. */
    public function load_(array $found, array $with): array
    {
        $grouped = [];
        foreach ($with as $path => $change) {
            [$name, $rest] = explode('.', $path, 2) + [1 => null];
            $grouped[$name] ??= [null, []];
            if ($rest === null) {
                $grouped[$name][0] = $change;
            } else {
                $grouped[$name][1][$rest] = $change;
            }
        }
        foreach ($grouped as $name => [$change, $nested]) {
            $relation = $this->relationOf_($this->sample_(), $name)->detach_();
            $relation->isArray_ = $relation->isArray_ || $this->isArray_;
            if ($change !== null) {
                $change($relation);
            }
            $relation->with_ = [...$relation->with_, ...$nested];
            $column = array_key_first($relation->link_);
            $own = $relation->link_[$column];
            $between = $relation->via_ === null ? null : $relation->through($found);
            $query = clone $relation;
            $query->from_ ??= [$query->tableName_(), $query->tableName_()];
            $query->filterBy($between ?? $found);
            $read = fn (object|array $record, string $name) => is_array($record) ? $record[$name] : static::read_($record, $name);
            $byKey = [];
            foreach ($query->find_() as $one) {
                $byKey[$read($one, $column)][] = $one;
            }
            if ($between !== null) {
                $viaLink = is_array($relation->via_) ? $relation->via_[1]->link_ : $relation->via_->link_;
                $first = array_key_first($viaLink);
                $made = [];
                foreach ($between as $row) {
                    foreach ($byKey[$read($row, $own)] ?? [] as $one) {
                        $made[$read($row, $first)][] = $one;
                    }
                }
                [$byKey, $own] = [$made, $viaLink[$first]];
            }
            foreach ($found as $index => $record) {
                $mine = $byKey[$read($record, $own) ?? ''] ?? [];
                $value = $relation->isMultiple_ ? $relation->index_($mine) : ($mine[0] ?? null);
                if (is_array($record)) {
                    $found[$index][$name] = $value;
                } else {
                    static::relate_($record, $name, $value);
                    $relation->invert($relation->isMultiple_ ? $value : [$value], $record);
                }
            }
        }
        return $found;
    }
    private function invert(array $records, object $owner): void
    {
        foreach ($this->inverse_ === null ? [] : $records as $record) {
            if (is_object($record)) {
                static::relate_($record, $this->inverse_, $this->relationOf_($record, $this->inverse_)->isMultiple_ ? [$owner] : $owner);
            }
        }
    }
    protected function all_(): array
    {
        $owner = $this->owner_;
        $found = $this->find_();
        if ($owner !== null) {
            $this->invert($found, $owner);
        }
        return $this->index_($found);
    }
    /** The first record, as Yii reads it: without a LIMIT, so FOR UPDATE and reads touch every row that matches. */
    protected function one_(): object|array|null
    {
        $owner = $this->owner_;
        $found = $this->find_()[0] ?? null;
        if ($owner !== null && $found !== null) {
            $this->invert([$found], $owner);
        }
        return $found;
    }
    protected function prepared_(): static { $query = clone $this; $query->prepare(); return $query; }
}

/** A condition that is a statement's already. */
final class Fixed implements Node { private function __construct(private ?array $node) {} public static function of(?array $node): self { return new self($node); } public function node_(array $parameters = []): ?array { return $this->node; } }

/** One column of a migration: `$this->integer()->notNull()->defaultValue(0)`. */
class Column
{
    private array $is = ['nullable' => true, 'default' => null, 'unsigned' => false, 'scale' => 0];
    public bool $isKey = false;
    public bool $isUnique = false;
    public ?array $foreign_ = null;
    public function __construct(string $type, int $scale = 0, int|string|null $length = null)
    {
        $this->is = [...$this->is, ...\TlaPhp\column_size($type, $length)];
        if ($type === 'boolean' || $type === 'json') {
            $this->is['php'] = $type;
        }
        $this->isKey = in_array($type, ['pk', 'upk', 'bigpk', 'ubigpk', 'primarykey', 'bigprimarykey', 'smallprimarykey', 'uuidprimarykey'], true);
        $this->is['type'] = match ($type) {
            'pk', 'upk', 'bigpk', 'ubigpk', 'primarykey', 'bigprimarykey', 'smallprimarykey', 'int', 'integer', 'smallint', 'smallinteger', 'tinyint', 'tinyinteger', 'bigint', 'biginteger', 'boolean', 'bit', 'mediumint' => 'int',
            'string', 'varchar', 'text', 'char', 'json', 'binary', 'uuid', 'uuidprimarykey', 'enum', 'longtext', 'mediumtext' => 'string',
            'decimal', 'money' => 'decimal', 'float', 'double', 'real' => 'float', 'datetime', 'timestamp' => 'datetime', 'date' => 'date',
            default => \TlaPhp\unsupported("The column type {$type} is not modelled"),
        };
        $this->is['scale'] = $scale;
        $this->is['nullable'] = !$this->isKey;
    }
    /** From text such as `string(32) NOT NULL DEFAULT 'new'`. */
    public static function parse(string $definition): static
    {
        if (preg_match('/^\s*(\w+)\s*(?:\((\d+)(?:\s*,\s*(\d+))?\))?(.*)$/s', $definition, $match) !== 1) {
            \TlaPhp\unsupported("The column definition {$definition} is not modelled");
        }
        $column = new static(strtolower($match[1]), (int) $match[3], $match[2]);
        $rest = $match[4];
        $column->isKey = $column->isKey || stripos($rest, 'primary key') !== false;
        $column->isUnique = preg_match('/\bunique\b/i', $rest) === 1;
        if (preg_match('/\bcollate\s+[\'"]?(\w+)/i', $rest, $collation) === 1) {
            $column->append("COLLATE {$collation[1]}");
        }
        $column->is['unsigned'] = preg_match('/\bunsigned\b/i', $rest) === 1;
        $column->is['nullable'] = !$column->isKey && stripos($rest, 'not null') === false;
        if (preg_match("/\\bdefault\\s+('[^']*'|[\\w.()+-]+)/i", $rest, $default) === 1) {
            $text = $default[1];
            $column->is['default'] = match (true) { strtoupper($text) === 'NULL' => null, preg_match('/^(current_timestamp|now)/i', $text) === 1 => ['now'], $text[0] === "'" => substr($text, 1, -1), is_numeric($text) => $text + 0, default => \TlaPhp\unsupported("The default {$text} is not modelled") };
        }
        return $column;
    }
    private function set(string $what, mixed $value): static { $this->is[$what] = $value; return $this; }
    public function notNull(bool $notNull = true): static { return $this->set('nullable', !$notNull); }
    public function null(bool $null = true): static { return $this->set('nullable', $null); }
    public function unsigned(bool $unsigned = true): static { return $this->set('unsigned', $unsigned); }
    public function unique(bool $unique = true): static { $this->isUnique = $unique; return $this; }
    public function defaultValue(mixed $default): static { return $this->set('default', $default instanceof Node ? $this->now($default) : Condition::plain($default)); }
    public function defaultExpression($default): static { return $this->set('default', $this->now($default)); }
    private function now(mixed $default): array { return preg_match('/^(current_timestamp|now)/i', $default instanceof Node ? $default->text_() : $default) === 1 ? ['now'] : \TlaPhp\unsupported('This default expression is not modelled'); }
    /** Only a collation has an effect here. */
    public function append(string $sql): static { if (preg_match('/\bcollate\s+[\'"]?(\w+)/i', $sql, $match) === 1) { $this->is += \TlaPhp\column_size('longtext', null, $match[1]); } elseif (trim($sql) !== '') { \TlaPhp\unsupported("This part of a column is not modelled: {$sql}"); } return $this; }
    public function comment(?string $comment): static { return $this; }
    public function after(string $after): static { return $this; }
    public function first(): static { return $this; }
    public function toArray_(): array { return $this->is; }
}

/** The changes of migrations. */
final class Tables
{
    /**
     * Values as the type of their column has them in PHP: Yii casts before it sends a statement,
     * so 'abc' in an integer column is 0 and '' is NULL, and the database sees no error.
     */
    public static function typed(string $table, array $values, bool $castsDecimals = false): array
    {
        $columns = \TlaPhp\op('columns', Condition::clean($table))['columns'] ?? [];
        foreach ($values as $name => $node) {
            if (isset($columns[$name]) && $node[0] === 'val') {
                $values[$name] = ['val', self::cast($columns[$name], $node[1], $castsDecimals)];
            }
        }
        return $values;
    }
    private static function cast(array $column, mixed $value, bool $castsDecimals): mixed
    {
        return match (true) {
            $value === null || $column['type'] === 'string' => $value,
            $value === '' => null,
            $column['type'] === 'int' && ($column['php'] ?? '') === 'boolean' => (int) (bool) $value,
            $column['type'] === 'int' => (int) $value,
            $column['type'] === 'float', $column['type'] === 'decimal' && $castsDecimals => (float) $value,
            default => $value,
        };
    }
    public static function create(string $table, array $columns): void
    {
        [$declared, $id, $unique] = [[], null, []];
        foreach ($columns as $name => $column) {
            if (is_int($name)) {
                if (preg_match('/^\s*primary key\s*\(([^)]*)\)/i', (string) $column, $match) !== 1) {
                    \TlaPhp\unsupported("This part of a table is not modelled: {$column}");
                }
                $key = array_map(fn ($one) => trim($one, ' `"[]'), explode(',', $match[1]));
                $id = count($key) === 1 ? $key[0] : $id;
                $unique = count($key) === 1 ? $unique : [...$unique, $key];
                continue;
            }
            $column = $column instanceof Column ? $column : Column::parse((string) $column);
            $declared[$name] = $column->toArray_();
            $id = $column->isKey ? $name : $id;
            $unique = $column->isUnique ? [...$unique, [$name]] : $unique;
        }
        \TlaPhp\op('declare', Condition::clean($table), $declared, $id, $unique, []);
    }
    public static function change(string $table, array $columns = [], array $unique = [], array $foreign = []): void
    {
        $table = Condition::clean($table);
        $known = \TlaPhp\op('columns', $table) ?? throw new \RuntimeException("The table {$table} does not exist");
        $declared = [];
        foreach ($columns as $name => $column) {
            $column = $column instanceof Column ? $column : Column::parse((string) $column);
            $declared[$name] = $column->toArray_();
            $unique = $column->isUnique ? [...$unique, [$name]] : $unique;
        }
        \TlaPhp\op('declare', $table, $declared, $known['id'], $unique, $foreign);
    }
    public static function key(string $table, array $columns): void
    {
        $table = Condition::clean($table);
        \TlaPhp\op('declare', $table, [], count($columns) === 1 ? $columns[0] : null, count($columns) === 1 ? [] : [$columns], []);
    }
    public static function list(mixed $columns): array { return is_array($columns) ? array_values($columns) : array_map(trim(...), explode(',', $columns)); }
    public static function foreign(mixed $columns, string $table, mixed $others, ?string $delete): array { return ['column' => self::list($columns)[0], 'table' => Condition::clean($table), 'on' => self::list($others)[0], 'delete' => match (strtoupper((string) $delete)) { 'CASCADE' => 'cascade', 'SET NULL' => 'set null', default => 'restrict' }]; }
}
}
