<?php

declare(strict_types=1);

// CakePHP 5's ORM and database layer, as the interpreter of `tla php` runs them. They answer as the
// framework does, and parts follow its code: see THIRD-PARTY.md. What is not here is an error, never
// ignored. This file is read, never executed.

namespace Cake\Core\Exception { class CakeException extends \RuntimeException {} }
namespace Cake\Database\Exception {
class DatabaseException extends \Cake\Core\Exception\CakeException {}
/** As in CakePHP 5.4: the code is an int, `errorInfo` is on the previous PDOException (Database/Exception/QueryException.php:39). */
class QueryException extends \PDOException { public ?array $errorInfo = null; }
class NestedTransactionRollbackException extends \Cake\Core\Exception\CakeException { public function __construct() { parent::__construct('Cannot commit transaction - rollback() has been already called in the nested transaction', 500); } }
}
namespace Cake\Datasource\Exception {
class RecordNotFoundException extends \Cake\Core\Exception\CakeException {}
class InvalidPrimaryKeyException extends \Cake\Core\Exception\CakeException {}
}
namespace Cake\ORM\Exception {
/** Message as in ORM/Exception/PersistenceFailedException.php:27-48: `Entity save failure. Found the following errors (email._isUnique: "…").` */
class PersistenceFailedException extends \Cake\Core\Exception\CakeException
{
    private $entity;
    public function __construct($entity, array|string $message)
    {
        $this->entity = $entity;
        if (is_array($message)) {
            $errors = [];
            $flatten = function (array $errors, string $path) use (&$flatten, &$found) { foreach ($errors as $key => $error) { is_array($error) ? $flatten($error, $path . $key . '.') : $found[] = $path . $key . ': "' . $error . '"'; } };
            $flatten($entity->getErrors(), '');
            $message = 'Entity ' . $message[0] . ' failure.' . ($found ?? [] ? ' Found the following errors (' . implode(', ', $found) . ').' : '');
        }
        parent::__construct($message);
    }
    public function getEntity() { return $this->entity; }
}
class RolledbackTransactionException extends \Cake\Core\Exception\CakeException { public function __construct(string $table) { parent::__construct("The afterSave event in `{$table}` is aborting the transaction before the save process is done."); } }
class MissingTableClassException extends \Cake\Core\Exception\CakeException {}
}
namespace Cake\Http\Exception {
class HttpException extends \Cake\Core\Exception\CakeException { public function __construct(?string $message = null, ?int $code = null, ?\Throwable $previous = null) { parent::__construct($message ?? '', $code ?? $this->defaultCode_, $previous); } protected int $defaultCode_ = 500; }
class BadRequestException extends HttpException { protected int $defaultCode_ = 400; }
class ForbiddenException extends HttpException { protected int $defaultCode_ = 403; }
class NotFoundException extends HttpException { protected int $defaultCode_ = 404; }
class ConflictException extends HttpException { protected int $defaultCode_ = 409; }
class ServiceUnavailableException extends HttpException { protected int $defaultCode_ = 503; }
}

namespace Cake\Utility {
/** The rules of Utility/Inflector.php (:30-330), without its cache. */
class Inflector
{
    private const PLURAL = ['/(s)tatus$/i' => '\1tatuses', '/(quiz)$/i' => '\1zes', '/^(ox)$/i' => '\1\2en', '/([m|l])ouse$/i' => '\1ice', '/(matr|vert)(ix|ex)$/i' => '\1ices', '/(x|ch|ss|sh)$/i' => '\1es', '/([^aeiouy]|qu)y$/i' => '\1ies', '/(hive)$/i' => '\1s', '/(chef)$/i' => '\1s', '/(?:([^f])fe|([lre])f)$/i' => '\1\2ves', '/sis$/i' => 'ses', '/([ti])um$/i' => '\1a', '/(p)erson$/i' => '\1eople', '/(?<!u)(m)an$/i' => '\1en', '/(c)hild$/i' => '\1hildren', '/(buffal|tomat)o$/i' => '\1\2oes', '/(alumn|bacill|cact|foc|fung|nucle|radi|stimul|syllab|termin)us$/i' => '\1i', '/us$/i' => 'uses', '/(alias)$/i' => '\1es', '/(ax|cris|test)is$/i' => '\1es', '/s$/' => 's', '/^$/' => '', '/$/' => 's',];
    private const SINGULAR = ['/(s)tatuses$/i' => '\1\2tatus', '/^(.*)(menu)s$/i' => '\1\2', '/(quiz)zes$/i' => '\\1', '/(matr)ices$/i' => '\1ix', '/(vert|ind)ices$/i' => '\1ex', '/^(ox)en/i' => '\1', '/(alias|lens)(es)*$/i' => '\1', '/(alumn|bacill|cact|foc|fung|nucle|radi|stimul|syllab|termin|viri?)i$/i' => '\1us', '/([ftw]ax)es/i' => '\1', '/(cris|ax|test)es$/i' => '\1is', '/(shoe)s$/i' => '\1', '/(o)es$/i' => '\1', '/ouses$/' => 'ouse', '/([^a])uses$/' => '\1us', '/([m|l])ice$/i' => '\1ouse', '/(x|ch|ss|sh)es$/i' => '\1', '/(m)ovies$/i' => '\1\2ovie', '/(s)eries$/i' => '\1\2eries', '/(s)pecies$/i' => '\1\2pecies', '/([^aeiouy]|qu)ies$/i' => '\1y', '/(tive)s$/i' => '\1', '/(hive)s$/i' => '\1', '/(drive)s$/i' => '\1', '/([le])ves$/i' => '\1f', '/([^rfoa])ves$/i' => '\1fe', '/(^analy)ses$/i' => '\1sis', '/(analy|diagno|^ba|(p)arenthe|(p)rogno|(s)ynop|(t)he)ses$/i' => '\1\2sis', '/([ti])a$/i' => '\1um', '/(p)eople$/i' => '\1\2erson', '/(m)en$/i' => '\1an', '/(c)hildren$/i' => '\1\2hild', '/(n)ews$/i' => '\1\2ews', '/eaus$/' => 'eau', '/^(.*us)$/' => '\\1', '/s$/i' => '',];
    private const IRREGULAR = ['atlas' => 'atlases', 'beef' => 'beefs', 'brief' => 'briefs', 'brother' => 'brothers', 'cafe' => 'cafes', 'child' => 'children', 'cookie' => 'cookies', 'corpus' => 'corpuses', 'cow' => 'cows', 'criterion' => 'criteria', 'ganglion' => 'ganglions', 'genie' => 'genies', 'genus' => 'genera', 'graffito' => 'graffiti', 'hoof' => 'hoofs', 'loaf' => 'loaves', 'man' => 'men', 'money' => 'monies', 'mongoose' => 'mongooses', 'move' => 'moves', 'mythos' => 'mythoi', 'niche' => 'niches', 'numen' => 'numina', 'occiput' => 'occiputs', 'octopus' => 'octopuses', 'opus' => 'opuses', 'ox' => 'oxen', 'penis' => 'penises', 'person' => 'people', 'sex' => 'sexes', 'soliloquy' => 'soliloquies', 'testis' => 'testes', 'trilby' => 'trilbys', 'turf' => 'turfs', 'potato' => 'potatoes', 'hero' => 'heroes', 'tooth' => 'teeth', 'goose' => 'geese', 'foot' => 'feet', 'foe' => 'foes', 'sieve' => 'sieves', 'cache' => 'caches',];
    private const UNINFLECTED = ['.*[nrlm]ese', '.*data', '.*deer', '.*fish', '.*measles', '.*ois', '.*pox', '.*sheep', 'people', 'feedback', 'stadia', '.*?media', 'chassis', 'clippers', 'debris', 'diabetes', 'equipment', 'gallows', 'graffiti', 'headquarters', 'information', 'innings', 'news', 'nexus', 'pokemon', 'proceedings', 'research', 'sea[- ]bass', 'series', 'species', 'weather',];

    private static function irregular_(string $word, array $words, \Closure $suffix): ?string
    {
        $list = implode('|', $words);
        if (preg_match('/(.*?(?:\b|_))(' . $list . ')$/i', $word, $regs) !== 1 && preg_match('/(.*?(?:\b|[a-z]))(' . implode('|', array_map('ucfirst', $words)) . ')$/', $word, $regs) !== 1) {
            return null;
        }
        return $regs[1] . substr($regs[2], 0, 1) . $suffix(strtolower($regs[2]));
    }
    public static function pluralize(string $word): string
    {
        $made = self::irregular_($word, array_keys(self::IRREGULAR), fn (string $found) => substr(self::IRREGULAR[$found], 1));
        if ($made !== null) {
            return $made;
        }
        if (preg_match('/^(' . implode('|', self::UNINFLECTED) . ')$/i', $word) === 1) {
            return $word;
        }
        foreach (self::PLURAL as $rule => $replacement) {
            if (preg_match($rule, $word) === 1) {
                return (string) preg_replace($rule, $replacement, $word);
            }
        }
        return $word;
    }
    public static function singularize(string $word): string
    {
        $made = self::irregular_($word, array_values(self::IRREGULAR), function (string $found) { $suffix = array_search($found, self::IRREGULAR, true); return $suffix ? substr($suffix, 1) : ''; });
        if ($made !== null) {
            return $made;
        }
        if (preg_match('/^(' . implode('|', self::UNINFLECTED) . ')$/i', $word) === 1) {
            return $word;
        }
        foreach (self::SINGULAR as $rule => $replacement) {
            if (preg_match($rule, $word) === 1) {
                return (string) preg_replace($rule, $replacement, $word);
            }
        }
        return $word;
    }
    public static function humanize(string $string, string $delimiter = '_'): string
    {
        $words = explode(' ', str_replace($delimiter, ' ', $string));
        foreach ($words as $index => $word) {
            $words[$index] = mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1);
        }
        return implode(' ', $words);
    }
    public static function camelize(string $string, string $delimiter = '_'): string { return str_replace(' ', '', self::humanize($string, $delimiter)); }
    public static function delimit(string $string, string $delimiter = '_'): string { return mb_strtolower((string) preg_replace('/(?<=\w)([A-Z])/', $delimiter . '\1', $string)); }
    public static function underscore(string $string): string { return self::delimit(str_replace('-', '_', $string), '_'); }
    public static function dasherize(string $string): string { return self::delimit(str_replace('_', '-', $string), '-'); }
    public static function tableize(string $className): string { return self::pluralize(self::underscore($className)); }
    public static function classify(string $tableName): string { return self::camelize(self::singularize($tableName)); }
    public static function variable(string $string): string { $camelized = self::camelize(self::underscore($string)); return strtolower(substr($camelized, 0, 1)) . substr($camelized, 1); }
}
class Text { public static function uuid(): string { $text = \TlaPhp\token(); return substr($text, 0, 8) . '-' . substr($text, 8, 4) . '-4' . substr($text, 13, 3) . '-a' . substr($text, 17, 3) . '-' . substr($text, 20, 12); } }
class Hash { public static function get($data, $path, $default = null) { foreach (is_array($path) ? $path : explode('.', (string) $path) as $key) { if (!is_array($data) || !isset($data[$key])) { return $default; } $data = $data[$key]; } return $data; } }
}

namespace Cake\Core {
/** Only knows what boot() writes: the application's bootstrap does not run. */
class Configure
{
    private static array $values = [];
    public static function write($config, $value = null): void
    {
        foreach (is_array($config) ? $config : [$config => $value] as $name => $one) {
            $at = &self::$values;
            foreach (explode('.', $name) as $key) {
                $at = &$at[$key];
            }
            $at = $one;
            unset($at);
        }
    }
    public static function check(string $var): bool { return \Cake\Utility\Hash::get(self::$values, $var) !== null; }
    public static function read(?string $var = null, $default = null)
    {
        $value = \Cake\Utility\Hash::get(self::$values, $var, $default);
        return $value ?? ($default === null ? \TlaPhp\unsupported("Nothing says what Configure::read('{$var}') is: use Configure::write() in the scenario's boot()") : $default);
    }
    public static function readOrFail(string $var) { return self::read($var); }
}
}

namespace Cake\Log { class Log { public static function __callStatic(string $name, array $arguments) { return true; } } trait LogTrait { public function log(string $message, $level = 'error', $context = []): bool { return true; } } }

namespace Cake\I18n {
class DateTime extends \DateTimeImmutable implements \Stringable, \JsonSerializable
{
    /** The time zone is the default of PHP, as a name (`UTC`), not as an offset. */
    public function __construct($time = 'now', $timezone = null) { parent::__construct($time, $timezone ?? new \DateTimeZone(date_default_timezone_get())); }
    public static function now($tz = null): static { return new static('now', $tz); }
    public static function parse($time, $tz = null): static { return new static($time, $tz); }
    private function move(int $by, string $unit): static { return $this->modify(($by < 0 ? '' : '+') . "{$by} {$unit}"); }
    public function addSeconds(int $value): static { return $this->move($value, 'seconds'); }
    public function addMinutes(int $value): static { return $this->move($value, 'minutes'); }
    public function addHours(int $value): static { return $this->move($value, 'hours'); }
    public function addDays(int $value): static { return $this->move($value, 'days'); }
    public function subSeconds(int $value): static { return $this->move(-$value, 'seconds'); }
    public function subMinutes(int $value): static { return $this->move(-$value, 'minutes'); }
    public function subHours(int $value): static { return $this->move(-$value, 'hours'); }
    public function subDays(int $value): static { return $this->move(-$value, 'days'); }
    public function isPast(): bool { return $this->getTimestamp() < time(); }
    public function isFuture(): bool { return $this->getTimestamp() > time(); }
    public function lessThan(\DateTimeInterface $other): bool { return $this->getTimestamp() < $other->getTimestamp(); }
    public function greaterThan(\DateTimeInterface $other): bool { return $this->getTimestamp() > $other->getTimestamp(); }
    public function addWeeks(int $value): static { return $this->move($value * 7, 'days'); }
    public function subWeeks(int $value): static { return $this->move(-$value * 7, 'days'); }
    /** Chronos stops at the end of the month: January 31 plus a month is February 28 (chronos/src/Chronos.php, addMonths without overflow). */
    public function addMonths(int $value): static
    {
        $day = (int) $this->format('j');
        $first = $this->setDate((int) $this->format('Y'), (int) $this->format('n'), 1)->modify(($value < 0 ? '' : '+') . "{$value} months");
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, (int) $first->format('t')));
    }
    public function subMonths(int $value): static { return $this->addMonths(-$value); }
    public function addYears(int $value): static { return $this->addMonths($value * 12); }
    public function subYears(int $value): static { return $this->addMonths(-$value * 12); }
    public function startOfDay(): static { return $this->setTime(0, 0, 0); }
    public function endOfDay(): static { return $this->setTime(23, 59, 59); }
    public function startOfMonth(): static { return $this->setDate((int) $this->format('Y'), (int) $this->format('n'), 1)->setTime(0, 0, 0); }
    public function endOfMonth(): static { return $this->setDate((int) $this->format('Y'), (int) $this->format('n'), (int) $this->format('t'))->setTime(23, 59, 59); }
    public function diffInDays($other = null, bool $absolute = true): int { $seconds = (($other ?? static::now())->getTimestamp() - $this->getTimestamp()); return (int) ($absolute ? floor(abs($seconds) / 86400) : ($seconds < 0 ? ceil($seconds / 86400) : floor($seconds / 86400))); }
    public function toDateTimeString(): string { return $this->format('Y-m-d H:i:s'); }
    public function toDateString(): string { return $this->format('Y-m-d'); }
    public function __toString(): string { return $this->format('Y-m-d H:i:s'); }
    public function jsonSerialize(): mixed { return $this->format('Y-m-d\TH:i:sP'); }
}
class FrozenTime extends DateTime {}
class Date extends DateTime { public function __construct($time = 'now', $tz = null) { parent::__construct((new \DateTimeImmutable($time))->format('Y-m-d')); } public function __toString(): string { return $this->format('Y-m-d'); } }
}

namespace Cake\Event {
interface EventInterface { const MODELLED_BY = Event::class; }
class Event implements EventInterface
{
    private string $name;
    private $subject;
    private array $data;
    private $result = null;
    private bool $isStopped = false;
    public function __construct(string $name, ?object $subject = null, array $data = []) { [$this->name, $this->subject, $this->data] = [$name, $subject, $data]; }
    public function getName(): string { return $this->name; }
    public function getSubject(): object { return $this->subject; }
    public function getData(?string $key = null) { return $key === null ? $this->data : ($this->data[$key] ?? null); }
    public function getResult() { return $this->result; }
    public function setResult($value = null): static { $this->result = $value; return $this; }
    public function stopPropagation(): void { $this->isStopped = true; }
    public function isStopped(): bool { return $this->isStopped; }
}
class EventManager
{
    private static ?EventManager $shared = null;
    private array $listeners = [];
    public static function instance($manager = null): static { return self::$shared ??= new static(); }
    public function on($eventKey, $options = [], ?callable $callable = null): static
    {
        if ($eventKey instanceof EventListenerInterface) {
            foreach ($eventKey->implementedEvents() as $name => $method) {
                $this->listeners[$name][] = is_string($method) ? [$eventKey, $method] : \TlaPhp\unsupported('Listeners with options are not modelled');
            }
            return $this;
        }
        $this->listeners[$eventKey][] = is_callable($options) ? $options : $callable;
        return $this;
    }
    public function dispatch($event): EventInterface
    {
        $event = is_string($event) ? new Event($event) : $event;
        foreach ($this->listeners[$event->getName()] ?? [] as $listener) {
            if ($event->isStopped()) {
                break;
            }
            $result = $listener($event, ...array_values($event->getData()));
            if ($result === false) {
                $event->stopPropagation();
            }
            if ($result !== null) {
                $event->setResult($result);
            }
        }
        return $event;
    }
}
interface EventListenerInterface { public function implementedEvents(): array; }
trait EventDispatcherTrait { public function getEventManager() { return EventManager::instance(); } public function dispatchEvent(string $name, array $data = [], ?object $subject = null): EventInterface { return EventManager::instance()->dispatch(new Event($name, $subject ?? $this, $data)); } }
}

namespace Cake\Cache {
/** One store. How long entries last comes from Cache::setConfig(); a configuration that is not set there (the application's config/app.php is not read) never runs out. */
class Cache
{
    private static array $durations = [];
    private static function tell(string $config): void
    {
        if (!isset(self::$durations[$config])) {
            \TlaPhp\note("Entries of CakePHP's cache `{$config}` never run out here: their duration is in the configuration, which is not read (Cache::setConfig() sets it).");
        }
    }
    private static function ttl(string $config): ?int { return self::$durations[$config] ?? null; }
    public static function setConfig(string|array $key, array $config = []): void
    {
        $name = is_array($key) ? \TlaPhp\unsupported('Cache::setConfig() with a list is not modelled') : $key;
        isset(self::$durations[$name]) && throw new \BadMethodCallException("Cannot reconfigure existing key \"{$name}\"");
        $duration = $config['duration'] ?? 3600;
        if (is_string($duration)) {
            preg_match('/^\+?(\d+) ?(second|minute|hour|day|week)s?$/', $duration, $found) === 1 || \TlaPhp\unsupported("The duration '{$duration}' of a cache configuration is not modelled");
            $duration = (int) $found[1] * ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$found[2]];
        }
        self::$durations[$name] = $duration;
    }
    public static function read(string $key, string $config = 'default') { $kept = \TlaPhp\op('cache_get', "{$config}:{$key}"); return $kept === null ? null : \TlaPhp\thaw($kept); }
    public static function write(string $key, $value, string $config = 'default'): bool { self::tell($config); return \TlaPhp\op('cache_put', "{$config}:{$key}", \TlaPhp\freeze($value), self::ttl($config)); }
    public static function add(string $key, $value, string $config = 'default'): bool { self::tell($config); return \TlaPhp\op('cache_add', "{$config}:{$key}", \TlaPhp\freeze($value), self::ttl($config)); }
    public static function delete(string $key, string $config = 'default'): bool { return \TlaPhp\op('cache_forget', "{$config}:{$key}"); }
    public static function increment(string $key, int $offset = 1, string $config = 'default') { return \TlaPhp\op('cache_increment', "{$config}:{$key}", $offset); }
    public static function decrement(string $key, int $offset = 1, string $config = 'default') { return \TlaPhp\op('cache_increment', "{$config}:{$key}", -$offset); }
    public static function remember(string $key, \Closure $default, string $config = 'default') { $value = self::read($key, $config); if ($value !== null) { return $value; } self::write($key, $value = $default(), $config); return $value; }
}
}

namespace Cake\Datasource {
interface EntityInterface {}
interface ConnectionInterface { const MODELLED_BY = \Cake\Database\Connection::class; }
class ConnectionManager { public static function get(string $name, bool $useAliases = true): ConnectionInterface { return \TlaPhp\Php\Container::get()->make(\Cake\Database\Connection::class); } }
}

namespace Cake\Database {

use Cake\Database\Expression\FunctionExpression;
use Cake\Database\Expression\QueryExpression;

interface ExpressionInterface {}

class Connection implements \Cake\Datasource\ConnectionInterface
{
    const IS_SHARED = true;
    private int $level = 0;
    private bool $isStarted = false;
    private bool $hasSavePoints = false;
    private ?Exception\NestedTransactionRollbackException $nested = null;
    private array $after = [];
    private $lastId = 0;

    /** The error of an empty IN comes when the SQL is made, not when the condition is added (Database/Expression/ComparisonExpression.php:216). */
    private static function assertComplete_(mixed $node): void
    {
        if (is_array($node)) {
            if (($node[0] ?? null) === 'cake_empty_in') {
                throw new Exception\DatabaseException("Impossible to generate condition with empty list of values for field ({$node[1]})");
            }
            foreach ($node as $one) {
                self::assertComplete_($one);
            }
        }
    }
    public function perform_(string $operation, mixed ...$arguments): mixed
    {
        self::assertComplete_($arguments);
        return \TlaPhp\Php\Db::perform(function ($error) {
            $previous = new \PDOException($error->getMessage());
            \TlaPhp\write_property($previous, 'code', $error->sqlState);
            $previous->errorInfo = [$error->sqlState, $error->errno, $error->text];
            return new Exception\QueryException('[default] ' . $error->getMessage(), (int) $error->sqlState, $previous);
        }, $operation, ...$arguments);
    }
    private function count_(mixed $result): StatementInterface
    {
        if (is_array($result) && isset($result['ids'])) {
            $this->lastId = \TlaPhp\Php\Db::lastId($result['ids'], $this->lastId);
            return new StatementInterface($result['rows'] ?? [], $result['count'], $this->lastId);
        }
        return is_array($result) ? new StatementInterface($result, count($result), $this->lastId) : new StatementInterface([], (int) $result, $this->lastId);
    }
    public function configName(): string { return 'default'; }
    // Its driver for MySQL connects with MYSQL_ATTR_FOUND_ROWS.
    public function execute(string $sql, array $params = [], array $types = []): StatementInterface { return $this->count_($this->perform_('sql', $sql, array_map(QueryExpression::plain(...), $params))); }
    public function run_(array $statement): StatementInterface { return $this->count_($this->perform_('statement', $statement)); }
    public function insert(string $table, array $values, array $types = []): StatementInterface { return $this->run_(\TlaPhp\Php\Db::insert($table, [array_map(QueryExpression::plain(...), $values)])); }
    public function update(string $table, array $values, array $conditions = [], array $types = []): StatementInterface { return $this->run_(\TlaPhp\Php\Db::update($table, array_map(QueryExpression::plain(...), $values), QueryExpression::build($conditions))); }
    public function delete(string $table, array $conditions = [], array $types = []): StatementInterface { return $this->run_(\TlaPhp\Php\Db::delete($table, QueryExpression::build($conditions))); }
    public function selectQuery($fields = [], $table = [], array $types = []) { \TlaPhp\unsupported('selectQuery() of the connection is not modelled: use a table or SQL'); }

    public function enableSavePoints(bool $enable = true): static { $this->hasSavePoints = $enable; return $this; }
    public function disableSavePoints(): static { $this->hasSavePoints = false; return $this; }
    public function isSavePointsEnabled(): bool { return $this->hasSavePoints; }
    public function inTransaction(): bool { return $this->isStarted; }
    public function begin(): void
    {
        if (!$this->isStarted) {
            $this->perform_('begin');
            [$this->level, $this->isStarted, $this->nested] = [0, true, null];
            return;
        }
        $this->level++;
        if ($this->hasSavePoints) {
            $this->perform_('savepoint', "LEVEL{$this->level}");
        }
    }
    public function commit(): bool
    {
        if (!$this->isStarted) {
            return false;
        }
        if ($this->level === 0) {
            if ($this->nested !== null) {
                $nested = $this->nested;
                $this->nested = null;
                throw $nested;
            }
            $this->isStarted = false;
            $isDone = \TlaPhp\Php\Db::inTransaction();
            $isDone ? $this->perform_('commit') : null;
            $after = $this->after;
            $this->after = [];
            foreach ($after as $callback) {
                $callback();
            }
            return $isDone;
        }
        if ($this->hasSavePoints) {
            $this->perform_('release', "LEVEL{$this->level}");
        }
        $this->level--;
        return true;
    }
    public function rollback(?bool $toBeginning = null): bool
    {
        if (!$this->isStarted) {
            return false;
        }
        if ($this->level === 0 || ($toBeginning ?? !$this->hasSavePoints)) {
            [$this->level, $this->isStarted, $this->nested, $this->after] = [0, false, null, []];
            \TlaPhp\Php\Db::inTransaction() ? $this->perform_('rollback') : null;
            return true;
        }
        $this->level--;
        if ($this->hasSavePoints) {
            $this->perform_('rollback_to', 'LEVEL' . ($this->level + 1));
        } else {
            $this->nested ??= new Exception\NestedTransactionRollbackException();
        }
        return true;
    }
    public function afterCommit(\Closure $callback): void { if ($this->isStarted) { $this->after[] = $callback; } else { $callback(); } }
    public function transactional(\Closure $callback): mixed
    {
        $this->begin();
        try {
            $result = $callback($this);
        } catch (\Throwable $error) {
            $this->rollback(false);
            throw $error;
        }
        if ($result === false) {
            $this->rollback(false);
            return false;
        }
        try {
            $this->commit();
        } catch (Exception\NestedTransactionRollbackException $error) {
            $this->rollback(false);
            throw $error;
        }
        return $result;
    }
}

class StatementInterface
{
    private array $rows;
    private int $count;
    private $lastId;
    public function __construct(array $rows, int $count, $lastId) { [$this->rows, $this->count, $this->lastId] = [$rows, $count, $lastId]; }
    private static function shape(array $row, string|int $mode): mixed { return match ($mode) { 'assoc' => $row, 'num' => array_values($row), 'obj' => (object) $row, default => \TlaPhp\unsupported('This fetch mode is not modelled') }; }
    public function fetch($mode = 'num'): mixed { return $this->rows === [] ? false : self::shape(array_shift($this->rows), $mode); }
    public function fetchAll($mode = 'num'): array { $rows = array_map(fn ($row) => self::shape($row, $mode), $this->rows); $this->rows = []; return $rows; }
    public function fetchAssoc(): array { return $this->rows === [] ? [] : array_shift($this->rows); }
    public function fetchColumn(int $position): mixed { return $this->rows === [] ? false : array_values(array_shift($this->rows))[$position]; }
    public function rowCount(): int { return $this->count; }
    public function lastInsertId(?string $table = null, ?string $column = null): string|int { return $this->lastId; }
    public function closeCursor(): void {}
}

class FunctionsBuilder
{
    private static function of(string $name, $expression, string $type): FunctionExpression { return new FunctionExpression(['fn', $name, [$expression === '*' ? ['*'] : (is_string($expression) ? \TlaPhp\Php\Db::parse($expression) : QueryExpression::value($expression))], false], $type); }
    public function sum($expression, array $types = []) { return self::of('sum', $expression, reset($types) === 'integer' ? 'integer' : 'float'); }
    public function avg($expression, array $types = []) { return self::of('avg', $expression, 'float'); }
    public function max($expression, array $types = []) { return self::of('max', $expression, reset($types) ?: 'float'); }
    public function min($expression, array $types = []) { return self::of('min', $expression, reset($types) ?: 'float'); }
    public function count($expression, array $types = []) { return self::of('count', $expression, 'integer'); }
    public function now(string $type = 'datetime') { return new FunctionExpression(['fn', 'now', [], false]); }
}
}
namespace Cake\Database\Expression {
use Cake\Database\ExpressionInterface;
use Cake\Database\Exception;

/** Conditions, as where() takes them. */
class QueryExpression implements ExpressionInterface
{
    private array $tests = [];
    private string $operator;
    public function __construct($conditions = [], $types = [], string $conjunction = 'AND')
    {
        $this->operator = strtolower($conjunction);
        $this->add($conditions);
    }
    public static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof ExpressionInterface => $value->node_(),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \Cake\I18n\Date => $value->format('Y-m-d'),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_bool($value) => (int) $value,
            is_object($value) => (string) $value,
            default => $value,
        };
    }
    /** A value inside an expression. */
    public static function value(mixed $value): array { $value = self::plain($value); return is_array($value) ? $value : ['val', $value]; }
    public static function build($conditions, string $operator = 'and'): ?array
    {
        if ($conditions === null || $conditions === []) {
            return null;
        }
        if ($conditions instanceof ExpressionInterface) {
            return $conditions->node_();
        }
        if ($conditions instanceof \Closure) {
            return self::build($conditions(new self()));
        }
        if (is_string($conditions)) {
            return \TlaPhp\Php\Db::parse($conditions);
        }
        $tests = [];
        foreach ($conditions as $key => $value) {
            if (is_int($key)) {
                $tests[] = self::build($value);
                continue;
            }
            if (in_array(strtoupper($key), ['AND', 'OR', 'XOR', 'NOT'], true)) {
                $inner = self::build($value, strtolower($key) === 'or' ? 'or' : 'and');
                $tests[] = strtoupper($key) === 'NOT' ? ['not', $inner] : (strtoupper($key) === 'XOR' ? \TlaPhp\unsupported('XOR is not modelled') : $inner);
                continue;
            }
            $tests[] = self::one($key, $value);
        }
        return \TlaPhp\Php\Db::join($operator, $tests);
    }
    private static function one(string $key, mixed $value): array
    {
        [$field, $operator] = explode(' ', trim($key), 2) + [1 => '='];
        $column = ['col', $field];
        $operator = strtoupper(trim($operator));
        if (str_ends_with($operator, '[]') || (is_array($value) && !in_array($operator, ['IN', 'NOT IN'], true))) {
            \TlaPhp\unsupported("Comparing {$field} with an array needs IN");
        }
        if ($value === null && !in_array($operator, ['IS', 'IS NOT'], true)) {
            throw new \InvalidArgumentException("Expression `{$field}` has invalid `null` value. If `null` is a valid value, operator (IS, IS NOT) is missing.");
        }
        if (in_array($operator, ['IN', 'NOT IN'], true)) {
            if ($value === []) {
                return ['cake_empty_in', $field];
            }
            $test = $value instanceof \Cake\ORM\Query\SelectQuery ? ['in', $column, $value->statement_()] : ['in', $column, array_map(self::value(...), array_values((array) $value))];
            return $operator === 'IN' ? $test : ['not', $test];
        }
        $isNull = $value === null ? ['null', $column] : ['op', '=', $column, self::value($value)];
        return match ($operator) {
            'IS' => $isNull,
            'IS NOT' => ['not', $isNull],
            'LIKE' => ['like', $column, self::value($value)],
            'NOT LIKE' => ['not', ['like', $column, self::value($value)]],
            '=', '<', '>', '<=', '>=', '<>' => ['op', $operator, $column, self::value($value)],
            '!=' => ['op', '<>', $column, self::value($value)],
            default => \TlaPhp\unsupported("The operator {$operator} is not modelled"),
        };
    }
    public function node_(): ?array { return \TlaPhp\Php\Db::join($this->operator, $this->tests); }
    public function add($conditions, array $types = []): static { $test = self::build($conditions, $this->operator); if ($test !== null) { $this->tests[] = $test; } return $this; }
    private function push(array $test): static { $this->tests[] = $test; return $this; }
    public function eq($field, $value, ?string $type = null): static { return $this->push(self::one("{$field} =", $value)); }
    public function notEq($field, $value, $type = null): static { return $this->push(self::one("{$field} <>", $value)); }
    public function gt($field, $value, $type = null): static { return $this->push(self::one("{$field} >", $value)); }
    public function gte($field, $value, $type = null): static { return $this->push(self::one("{$field} >=", $value)); }
    public function lt($field, $value, $type = null): static { return $this->push(self::one("{$field} <", $value)); }
    public function lte($field, $value, $type = null): static { return $this->push(self::one("{$field} <=", $value)); }
    public function isNull($field): static { return $this->push(self::one("{$field} IS", null)); }
    public function isNotNull($field): static { return $this->push(self::one("{$field} IS NOT", null)); }
    public function like($field, $value, $type = null): static { return $this->push(self::one("{$field} LIKE", $value)); }
    public function in($field, $values, $type = null): static { return $this->push(self::one("{$field} IN", $values)); }
    public function notIn($field, $values, $type = null): static { return $this->push(self::one("{$field} NOT IN", $values)); }
    public function between($field, $from, $to, $type = null): static { return $this->gte($field, $from)->lte($field, $to); }
    public function and($conditions, array $types = []): static { return new static($conditions instanceof \Closure ? $conditions(new static()) : $conditions); }
    public function or($conditions, array $types = []): static { return new static($conditions instanceof \Closure ? $conditions(new static([], [], 'OR')) : $conditions, [], 'OR'); }
    public function not($conditions, array $types = []): static { return $this->push(['not', self::build($conditions)]); }
}
class FunctionExpression implements ExpressionInterface { private array $node; private ?string $type; public function __construct(array $node, ?string $type = null) { [$this->node, $this->type] = [$node, $type]; } public function getReturnType(): string { return $this->type ?? 'string'; } /** What a query gives for it. */ public function cast_(mixed $value): mixed { return $value === null || is_object($value) ? $value : match ($this->type) { 'float' => (float) $value, 'integer' => (int) $value, 'string' => (string) $value, default => $value }; } public function node_(): array { return $this->node; } }
}

namespace Cake\Collection {
interface CollectionInterface extends \IteratorAggregate, \Countable, \JsonSerializable {}
class Collection implements CollectionInterface
{
    const NOT_MODELLED = ['lazy', 'buffered', 'nest', 'listNested', 'zip', 'zipWith', 'transpose', 'stopWhen', 'unfold', 'through', 'insert', 'sample', 'shuffle', 'cartesianProduct'];
    private array $items;
    public function __construct(iterable $items) { $this->items = is_array($items) ? $items : iterator_to_array($items); }
    private static function reader($path): \Closure { return $path instanceof \Closure ? $path : function ($item) use ($path) { foreach (explode('.', $path) as $key) { $item = is_array($item) || $item instanceof \ArrayAccess ? ($item[$key] ?? null) : ($item->{$key} ?? null); } return $item; }; }
    public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    public function toArray(bool $keepKeys = true): array { return $keepKeys ? $this->items : array_values($this->items); }
    public function toList(): array { return array_values($this->items); }
    public function jsonSerialize(): array { return $this->items; }
    public function count(): int { return count($this->items); }
    public function countKeys(): int { return count($this->items); }
    public function isEmpty(): bool { return $this->items === []; }
    public function first() { return $this->items === [] ? null : reset($this->items); }
    public function last() { return $this->items === [] ? null : end($this->items); }
    public function each(callable $callback): static { foreach ($this->items as $key => $item) { $callback($item, $key); } return $this; }
    public function map(callable $callback): Collection { $made = []; foreach ($this->items as $key => $item) { $made[$key] = $callback($item, $key); } return new Collection($made); }
    public function filter(?callable $callback = null): Collection { $kept = []; foreach ($this->items as $key => $item) { if ($callback === null ? $item : $callback($item, $key)) { $kept[$key] = $item; } } return new Collection($kept); }
    public function reject(callable $callback): Collection { return $this->filter(fn ($item, $key) => !$callback($item, $key)); }
    public function every(callable $callback): bool { foreach ($this->items as $key => $item) { if (!$callback($item, $key)) { return false; } } return true; }
    public function some(callable $callback): bool { foreach ($this->items as $key => $item) { if ($callback($item, $key)) { return true; } } return false; }
    public function contains($value): bool { return in_array($value, $this->items, true); }
    public function reduce(callable $callback, $initial = null) { return array_reduce($this->items, $callback, $initial); }
    public function extract($path): Collection { return new Collection(array_map(self::reader($path), $this->items)); }
    public function sumOf($path = null) { $sum = 0; foreach ($path === null ? $this->items : array_map(self::reader($path), $this->items) as $value) { $sum += $value; } return $sum; }
    public function max($path) { $read = self::reader($path); return array_reduce($this->items, fn ($best, $item) => $best === null || $read($item) > $read($best) ? $item : $best); }
    public function min($path) { $read = self::reader($path); return array_reduce($this->items, fn ($best, $item) => $best === null || $read($item) < $read($best) ? $item : $best); }
    public function groupBy($path): Collection { $read = self::reader($path); $groups = []; foreach ($this->items as $item) { $groups[$read($item)][] = $item; } return new Collection($groups); }
    public function indexBy($path): Collection { $read = self::reader($path); $made = []; foreach ($this->items as $item) { $made[$read($item)] = $item; } return new Collection($made); }
    public function countBy($path): Collection { return new Collection(array_map(count(...), $this->groupBy($path)->toArray())); }
    /** Collection/CollectionTrait.php:705-775: a key that is null is an error; with a group path the rows of a group are merged with `+`. */
    public function combine($keyPath, $valuePath, $groupPath = null): Collection
    {
        $key = self::reader($keyPath);
        $value = self::reader($valuePath);
        $group = $groupPath === null ? null : self::reader($groupPath);
        $made = [];
        foreach ($this->items as $index => $item) {
            $groupKey = $group === null ? null : $group($item);
            $mapKey = $key($item);
            if ($group !== null && $groupKey === null) {
                throw new \InvalidArgumentException('Cannot group by path that does not exist or contains a null value. Use a callback to return a default value for that path.');
            }
            if ($mapKey === null) {
                throw new \InvalidArgumentException('Cannot index by path that does not exist or contains a null value. Use a callback to return a default value for that path.');
            }
            if ($group === null) {
                $made[$mapKey] = $value($item);
            } else {
                $made[$groupKey] = ($made[$groupKey] ?? []) + [$mapKey => $value($item)];
            }
        }
        return new Collection($made);
    }
    public function take(int $length = 1, int $offset = 0): Collection { return new Collection(array_slice($this->items, $offset, $length, true)); }
    public function append(iterable $items): Collection { return new Collection([...$this->toList(), ...$items]); }
    /** Collection/Iterator/SortIterator.php:27-60: arsort()/asort() with the flag, dates by their timestamp when numeric. */
    public function sortBy($path, int $order = SORT_DESC, int $sort = SORT_NUMERIC): Collection
    {
        $read = self::reader($path);
        $results = [];
        foreach ($this->items as $key => $item) {
            $value = $read($item);
            $results[$key] = $value instanceof \DateTimeInterface && $sort === SORT_NUMERIC ? $value->format('U') : $value;
        }
        $order === SORT_DESC ? arsort($results, $sort) : asort($results, $sort);
        foreach (array_keys($results) as $key) {
            $results[$key] = $this->items[$key];
        }
        return new Collection($results);
    }
}
}

namespace Cake\Validation {
/** The rules of Cake\Validation\Validator that are modelled, with their messages (Validator.php, Validation.php). Others are refused by name. */
class Validator
{
    const WHEN_CREATE = 'create';
    const WHEN_UPDATE = 'update';
    const EMPTY_STRING = 1;
    const EMPTY_ARRAY = 2;
    private const HOSTNAME = '(?:[_\p{L}0-9][-_\p{L}0-9]*\.)*(?:[\p{L}0-9][-\p{L}0-9]{0,62})\.(?:(?:[a-z]{2}\.)?[a-z]{2,})';
    private array $fields_ = [];
    private array $required_ = [];
    private array $notEmpty_ = [];
    private bool $stop_ = false;

    public function __call(string $method, array $arguments): static { return \TlaPhp\unsupported("Validator::{$method}() is not modelled"); }
    public function setStopOnFailure(bool $stopOnFailure = true): static { $this->stop_ = $stopOnFailure; return $this; }
    private function ensure_(string $field): void { $this->fields_[$field] ??= ['presence' => false, 'empty' => false, 'flags' => 0, 'rules' => []]; }
    public function hasField(string $name): bool { return isset($this->fields_[$name]); }
    public function remove(string $field, ?string $rule = null): static { if ($rule === null) { unset($this->fields_[$field]); } else { unset($this->fields_[$field]['rules'][$rule]); } return $this; }

    public function add(string $field, array|string $name, array $rule = []): static
    {
        $this->ensure_($field);
        foreach (is_array($name) ? $name : [$name => $rule] as $key => $one) {
            if (!is_string($key) || !is_array($one)) {
                throw new \InvalidArgumentException('You cannot add validation rules without a `name` key. Update rules array to have string keys.');
            }
            if (isset($one['provider']) || isset($one['pass'])) {
                \TlaPhp\unsupported('A validation rule with `provider` or `pass` is not modelled');
            }
            $this->fields_[$field]['rules'][$key] = $one + ['rule' => $key, 'last' => $this->stop_, 'message' => null, 'on' => null];
        }
        return $this;
    }
    private function rule_(string $field, string $name, array|string $rule, ?string $message, mixed $when): static
    {
        return $this->add($field, $name, array_filter(['on' => $when, 'message' => $message]) + ['rule' => $rule]);
    }
    private static function text_(string $text, mixed ...$values): string { foreach ($values as $index => $value) { $text = str_replace("{{$index}}", (string) $value, $text); } return $text; }

    public function requirePresence(array|string $field, \Closure|string|bool $mode = true, ?string $message = null): static
    {
        foreach (is_string($field) ? [$field => ['mode' => $mode, 'message' => $message]] : $field as $name => $setting) {
            [$name, $setting] = is_int($name) ? [$setting, ['mode' => $mode, 'message' => $message]] : [$name, is_array($setting) ? $setting + ['mode' => $mode, 'message' => $message] : ['mode' => $setting, 'message' => $message]];
            $this->ensure_($name);
            $this->fields_[$name]['presence'] = $setting['mode'];
            if ($setting['message']) {
                $this->required_[$name] = $setting['message'];
            }
        }
        return $this;
    }
    private function allowEmpty_(string $field, int $flags, \Closure|string|bool $when, ?string $message): static
    {
        $this->ensure_($field);
        $this->fields_[$field]['empty'] = $when;
        $this->fields_[$field]['flags'] = $flags;
        if ($message) {
            $this->notEmpty_[$field] = $message;
        }
        return $this;
    }
    private static function invert_(\Closure|string|bool $when): \Closure|string|bool
    {
        return match (true) { $when === 'create' => 'update', $when === 'update' => 'create', $when instanceof \Closure => fn ($context): bool => !$when($context), default => $when };
    }
    public function allowEmptyString(string $field, ?string $message = null, \Closure|string|bool $when = true): static { return $this->allowEmpty_($field, self::EMPTY_STRING, $when, $message); }
    public function notEmptyString(string $field, ?string $message = null, \Closure|string|bool $when = false): static { return $this->allowEmpty_($field, self::EMPTY_STRING, self::invert_($when), $message); }
    public function allowEmptyArray(string $field, ?string $message = null, \Closure|string|bool $when = true): static { return $this->allowEmpty_($field, self::EMPTY_ARRAY, $when, $message); }
    public function notEmptyArray(string $field, ?string $message = null, \Closure|string|bool $when = false): static { return $this->allowEmpty_($field, self::EMPTY_ARRAY, self::invert_($when), $message); }

    public function notBlank(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'notBlank', 'notBlank', $message ?? 'This field cannot be left empty', $when); }
    public function alphaNumeric(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'alphaNumeric', 'alphaNumeric', $message ?? 'The provided value must be alphanumeric', $when); }
    public function lengthBetween(string $field, array $range, ?string $message = null, $when = null): static { count($range) === 2 || throw new \InvalidArgumentException('The $range argument requires 2 numbers'); return $this->rule_($field, 'lengthBetween', ['lengthBetween', ...array_values($range)], $message ?? self::text_('The length of the provided value must be between `{0}` and `{1}`, inclusively', ...array_values($range)), $when); }
    public function greaterThan(string $field, float|int $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'greaterThan', ['comparison', '>', $value], $message ?? self::text_('The provided value must be greater than `{0}`', $value), $when); }
    public function greaterThanOrEqual(string $field, float|int $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'greaterThanOrEqual', ['comparison', '>=', $value], $message ?? self::text_('The provided value must be greater than or equal to `{0}`', $value), $when); }
    public function lessThan(string $field, float|int $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'lessThan', ['comparison', '<', $value], $message ?? self::text_('The provided value must be less than `{0}`', $value), $when); }
    public function lessThanOrEqual(string $field, float|int $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'lessThanOrEqual', ['comparison', '<=', $value], $message ?? self::text_('The provided value must be less than or equal to `{0}`', $value), $when); }
    public function equals(string $field, mixed $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'equals', ['comparison', '==', $value], $message ?? self::text_('The provided value must be equal to `{0}`', $value), $when); }
    public function notEquals(string $field, mixed $value, ?string $message = null, $when = null): static { return $this->rule_($field, 'notEquals', ['comparison', '!=', $value], $message ?? self::text_('The provided value must not be equal to `{0}`', $value), $when); }
    public function boolean(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'boolean', 'boolean', $message ?? 'The provided value must be a boolean', $when); }
    public function email(string $field, bool $checkMX = false, ?string $message = null, $when = null): static { $checkMX && \TlaPhp\unsupported('email() with checkMX is not modelled'); return $this->rule_($field, 'email', 'email', $message ?? 'The provided value must be an e-mail address', $when); }
    public function minLength(string $field, int $min, ?string $message = null, $when = null): static { return $this->rule_($field, 'minLength', ['minLength', $min], $message ?? self::text_('The provided value must be at least `{0}` characters long', $min), $when); }
    public function maxLength(string $field, int $max, ?string $message = null, $when = null): static { return $this->rule_($field, 'maxLength', ['maxLength', $max], $message ?? self::text_('The provided value must be at most `{0}` characters long', $max), $when); }
    public function numeric(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'numeric', 'numeric', $message ?? 'The provided value must be numeric', $when); }
    public function naturalNumber(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'naturalNumber', ['naturalNumber', false], $message ?? 'The provided value must be a natural number', $when); }
    public function nonNegativeInteger(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'nonNegativeInteger', ['naturalNumber', true], $message ?? 'The provided value must be a non-negative integer', $when); }
    public function range(string $field, array $range, ?string $message = null, $when = null): static { count($range) === 2 || throw new \InvalidArgumentException('The $range argument requires 2 numbers'); return $this->rule_($field, 'range', ['range', ...array_values($range)], $message ?? self::text_('The provided value must be between `{0}` and `{1}`, inclusively', ...array_values($range)), $when); }
    public function inList(string $field, array $list, ?string $message = null, $when = null): static { return $this->rule_($field, 'inList', ['inList', $list], $message ?? self::text_('The provided value must be one of: `{0}`', implode(', ', $list)), $when); }
    public function uuid(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'uuid', 'uuid', $message ?? 'The provided value must be a UUID', $when); }
    public function integer(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'integer', 'isInteger', $message ?? 'The provided value must be an integer', $when); }
    public function array(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'array', 'isArray', $message ?? 'The provided value must be an array', $when); }
    public function scalar(string $field, ?string $message = null, $when = null): static { return $this->rule_($field, 'scalar', 'isScalar', $message ?? 'The provided value must be scalar', $when); }
    public function regex(string $field, string $regex, ?string $message = null, $when = null): static { return $this->rule_($field, 'regex', ['custom', $regex], $message ?? self::text_('The provided value must match against the pattern `{0}`', $regex), $when); }

    /** Validation.php: the checks by name. */
    private static function check_(string $rule, array $args, mixed $value): bool
    {
        $text = is_scalar($value) ? (string) $value : '';
        return match ($rule) {
            'notBlank' => ($value || is_bool($value) || is_numeric($value)) && is_scalar($value) && preg_match('/[^\s]+/m', $text) === 1,
            'alphaNumeric' => !((empty($value) && $value !== '0') || !is_scalar($value)) && preg_match('/^[\p{Ll}\p{Lm}\p{Lo}\p{Lt}\p{Lu}\p{Nd}]+$/Du', $text) === 1,
            'email' => is_string($value) && preg_match('/^[\p{L}0-9!#$%&\'*+\/=?^_`{|}~-]+(?:\.[\p{L}0-9!#$%&\'*+\/=?^_`{|}~-]+)*@' . self::HOSTNAME . '\z/ui', $value) === 1,
            'isInteger' => is_int($value) || (is_string($value) && is_numeric($value) && preg_match('/^-?[0-9]+\z/', $value) === 1),
            'numeric' => is_numeric($value),
            'boolean' => in_array($value, [true, false, 0, 1, '0', '1'], true),
            'naturalNumber' => is_scalar($value) && preg_match($args[0] ? '/^(?:0|[1-9][0-9]*)\z/' : '/^[1-9][0-9]*\z/', $text) === 1,
            'minLength' => is_scalar($value) && mb_strlen($text) >= $args[0],
            'maxLength' => is_scalar($value) && mb_strlen($text) <= $args[0],
            'lengthBetween' => is_scalar($value) && mb_strlen($text) >= $args[0] && mb_strlen($text) <= $args[1],
            'inList' => is_scalar($value) && in_array($text, array_map('strval', $args[0]), true),
            'range' => is_numeric($value) && (float) $value == $value && (isset($args[0], $args[1]) ? $value >= $args[0] && $value <= $args[1] : is_finite((float) $value)),
            'comparison' => (is_numeric($value) && is_numeric($args[1]) || in_array($args[0], ['==', '!='], true)) && match ($args[0]) { '>' => $value > $args[1], '<' => $value < $args[1], '>=' => $value >= $args[1], '<=' => $value <= $args[1], '==' => $value == $args[1], '!=' => $value != $args[1] },
            'custom' => is_scalar($value) && preg_match($args[0], $text) === 1,
            'isScalar' => is_scalar($value),
            'isArray' => is_array($value),
            'uuid' => is_scalar($value) && preg_match('/^[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[0-8][a-fA-F0-9]{3}-[089aAbB][a-fA-F0-9]{3}-[a-fA-F0-9]{12}\z/', $text) === 1,
            default => \TlaPhp\unsupported("Validation::{$rule}() is not modelled"),
        };
    }
    private static function isEmpty_(mixed $data, int $flags): bool
    {
        return $data === null || ($data === '' && ($flags & self::EMPTY_STRING)) || ($data === [] && ($flags & self::EMPTY_ARRAY));
    }
    private function required_(array $field, array $context): bool
    {
        $required = $field['presence'];
        if ($required instanceof \Closure) {
            return !$required($context);
        }
        return in_array($required, ['create', 'update'], true) ? ($required === 'create' && !$context['newRecord']) || ($required === 'update' && $context['newRecord']) : !$required;
    }
    private function canBeEmpty_(array $field, array $context): bool
    {
        $allowed = $field['empty'];
        if ($allowed instanceof \Closure) {
            return $allowed($context);
        }
        return (bool) (in_array($allowed, ['create', 'update'], true) ? ($allowed === 'create' && $context['newRecord']) || ($allowed === 'update' && !$context['newRecord']) : $allowed);
    }
    public function isPresenceRequired(string $field, bool $newRecord): bool { return isset($this->fields_[$field]) && !$this->required_($this->fields_[$field], ['newRecord' => $newRecord, 'data' => []]); }
    public function isEmptyAllowed(string $field, bool $newRecord): bool { return isset($this->fields_[$field]) && $this->canBeEmpty_($this->fields_[$field], ['newRecord' => $newRecord, 'data' => []]); }
    public function getRequiredMessage(string $field): ?string { return isset($this->fields_[$field]) ? ($this->required_[$field] ?? 'This field is required') : null; }
    public function getNotEmptyMessage(string $field): ?string
    {
        foreach ($this->fields_[$field]['rules'] ?? [] as $rule) {
            if ($rule['rule'] === 'notBlank' && $rule['message']) {
                return $rule['message'];
            }
        }
        return isset($this->fields_[$field]) ? ($this->notEmpty_[$field] ?? 'This field cannot be left empty') : null;
    }

    /** Validator.php:224-280, ValidationRule.php:104-156. @return array<string, array<string, string>> */
    public function validate(array $data, bool $newRecord = true, array $context = []): array
    {
        $errors = [];
        foreach ($this->fields_ as $name => $field) {
            $name = (string) $name;
            if (!empty($context['fields']) && !in_array($name, $context['fields'], true)) {
                continue;
            }
            $keyPresent = array_key_exists($name, $data);
            $scope = ['data' => $data, 'newRecord' => $newRecord, 'field' => $name] + $context;
            if (!$keyPresent && !$this->required_($field, $scope)) {
                $errors[$name]['_required'] = $this->getRequiredMessage($name);
                continue;
            }
            if (!$keyPresent) {
                continue;
            }
            $isEmpty = self::isEmpty_($data[$name], $field['flags']);
            if (!$this->canBeEmpty_($field, $scope) && $isEmpty) {
                $errors[$name]['_empty'] = $this->getNotEmptyMessage($name);
                continue;
            }
            if ($isEmpty) {
                continue;
            }
            foreach ($field['rules'] as $ruleName => $rule) {
                if (($rule['on'] === 'create' && !$newRecord) || ($rule['on'] === 'update' && $newRecord) || ($rule['on'] instanceof \Closure && !$rule['on']($scope))) {
                    continue;
                }
                $check = $rule['rule'];
                $result = $check instanceof \Closure ? $check($data[$name], $scope) : (is_array($check) ? self::check_($check[0], array_slice($check, 1), $data[$name]) : self::check_($check, [], $data[$name]));
                if ($result === true) {
                    continue;
                }
                $errors[$name][$ruleName] = is_string($result) ? $result : ($rule['message'] ?: 'The provided value is invalid');
                if ($rule['last']) {
                    break;
                }
            }
        }
        return $errors;
    }
}
}

namespace Cake\ORM {

use Cake\Database\Expression\QueryExpression;
use Cake\Utility\Inflector;

class Entity implements \Cake\Datasource\EntityInterface, \ArrayAccess, \JsonSerializable
{
    protected array $_accessible = ['*' => true];
    protected array $_hidden = [];
    protected array $_virtual = [];
    private array $fields_ = [];
    private array $original_ = [];
    private array $dirty_ = [];
    private array $errors_ = [];
    private array $originalFields_ = [];
    private array $invalid_ = [];
    private bool $visited_ = false;
    private bool $isNew_ = true;
    private string $source_ = '';

    public function __construct(array $properties = [], array $options = [])
    {
        $this->source_ = $options['source'] ?? '';
        if (($options['markNew'] ?? null) !== null) {
            $this->setNew($options['markNew']);
        }
        if ($properties) {
            $this->originalFields_ = array_keys($properties);
            if (($options['markClean'] ?? false) && !($options['useSetters'] ?? true)) {
                $this->fields_ = $properties;
                return;
            }
            $this->patch($properties, ['asOriginal' => true, 'setter' => $options['useSetters'] ?? true, 'guard' => $options['guard'] ?? false]);
        }
        if ($options['markClean'] ?? false) {
            $this->clean();
        }
    }
    private static function accessor(string $prefix, string $field): string { return "_{$prefix}" . Inflector::camelize($field); }
    /** What is written through it, as in `$entity->items[] = $x`, changes the field and does not make it dirty: save() leaves it out. */
    public function &__get(string $field)
    {
        if (array_key_exists($field, $this->fields_) && !method_exists($this, self::accessor('get', $field))) {
            return $this->fields_[$field];
        }
        $value = $this->get($field);
        return $value;
    }
    public function __set(string $field, $value) { $this->set($field, $value); }
    public function __isset(string $field): bool { return $this->get($field) !== null; }
    public function __unset(string $field) { $this->unset($field); }
    public function get(string $field) { $value = $this->fields_[$field] ?? null; $method = self::accessor('get', $field); return method_exists($this, $method) ? $this->{$method}($value) : $value; }
    public function getOriginal(string $field, bool $allowFallback = true)
    {
        if (array_key_exists($field, $this->original_)) {
            return $this->original_[$field];
        }
        return $allowFallback ? $this->get($field) : throw new \InvalidArgumentException("Cannot retrieve original value for field `{$field}`");
    }
    public function getOriginalValues(): array
    {
        $originals = $this->original_;
        foreach ($this->fields_ as $key => $value) {
            if (!array_key_exists($key, $originals) && in_array($key, $this->originalFields_, true)) {
                $originals[$key] = $value;
            }
        }
        return $originals;
    }
    public function getOriginalFields(): array { return $this->originalFields_; }
    public function isOriginalField(string $name): bool { return in_array($name, $this->originalFields_, true); }
    public function has($field): bool { foreach ((array) $field as $one) { if (!array_key_exists($one, $this->fields_)) { return false; } } return true; }
    public function hasValue(string $field): bool { return !in_array($this->get($field), [null, '', []], true); }
    public function set($field, $value = null, $options = []): static
    {
        return is_string($field) ? $this->patch([$field => $value], $options + ['guard' => false]) : $this->patch($field, (array) $value);
    }
    public function patch(array $values, array $options = []): static
    {
        $options += ['setter' => true, 'guard' => true, 'asOriginal' => false];
        if ($options['asOriginal']) {
            $this->originalFields_ = array_values(array_unique([...$this->originalFields_, ...array_map('strval', array_keys($values))]));
        }
        foreach ($values as $name => $value) {
            $name = (string) $name;
            if ($options['guard'] && !$this->isAccessible($name)) {
                continue;
            }
            if (!$options['asOriginal'] && !$this->isModified($name, $value)) {
                continue;
            }
            $this->dirty_[$name] = true;
            $method = self::accessor('set', $name);
            if ($options['setter'] && method_exists($this, $method)) {
                $value = $this->{$method}($value);
            }
            if (in_array($name, $this->originalFields_, true) && !array_key_exists($name, $this->original_) && array_key_exists($name, $this->fields_) && $value !== $this->fields_[$name]) {
                $this->original_[$name] = $this->fields_[$name];
            }
            $this->fields_[$name] = $value;
        }
        return $this;
    }
    /** Arrays are always taken as changed, equal objects (not entities) and equal scalars as not changed. */
    private function isModified(string $field, mixed $value): bool
    {
        if (!array_key_exists($field, $this->fields_)) {
            return true;
        }
        $existing = $this->fields_[$field] ?? null;
        if (($value === null || is_scalar($value)) && $existing === $value) {
            return false;
        }
        return !(is_object($value) && is_object($existing) && !$value instanceof \Cake\Datasource\EntityInterface && $existing == $value);
    }
    public function unset($field): static { foreach ((array) $field as $one) { unset($this->fields_[$one], $this->dirty_[$one]); } return $this; }
    public function isAccessible(string $field): bool { return $this->_accessible[$field] ?? $this->_accessible['*'] ?? false; }
    public function setAccess($field, bool $set): static { foreach ((array) $field as $one) { $this->_accessible[$one] = $set; } return $this; }
    public function isDirty(?string $field = null): bool { return $field === null ? $this->dirty_ !== [] : isset($this->dirty_[$field]); }
    public function setDirty(string $field, bool $isDirty = true): static { if ($isDirty) { $this->dirty_[$field] = true; } else { unset($this->dirty_[$field]); } return $this; }
    public function getDirty(): array { return array_keys($this->dirty_); }
    public function clean(): void { [$this->dirty_, $this->original_, $this->errors_, $this->invalid_] = [[], [], [], []]; $this->originalFields_ = array_keys($this->fields_); }
    public function isNew(): bool { return $this->isNew_; }
    public function setNew(bool $new): static { $this->isNew_ = $new; if ($new) { foreach (array_keys($this->fields_) as $name) { $this->dirty_[$name] = true; } } return $this; }
    /** Empty lists are no errors; entities and lists of entities in the fields count (EntityTrait.php:1011-1050). */
    public function hasErrors(bool $includeNested = true): bool
    {
        if (self::filled_($this->errors_) !== []) {
            return true;
        }
        if (!$includeNested || $this->visited_) {
            return false;
        }
        $this->visited_ = true;
        try {
            foreach ($this->fields_ as $value) {
                if (self::nestedHasErrors_($value)) {
                    return true;
                }
            }
        } finally {
            $this->visited_ = false;
        }
        return false;
    }
    private static function filled_(array $data): array
    {
        $kept = [];
        foreach ($data as $key => $value) {
            $value = is_array($value) ? self::filled_($value) : $value;
            if (!($value === [] || $value === '' || $value === null || $value === false)) {
                $kept[$key] = $value;
            }
        }
        return $kept;
    }
    private static function nestedHasErrors_(mixed $value): bool
    {
        if ($value instanceof Entity) {
            return $value->hasErrors();
        }
        foreach (is_array($value) ? $value : [] as $one) {
            if (self::nestedHasErrors_($one)) {
                return true;
            }
        }
        return false;
    }
    private static function nestedErrors_(mixed $value): array
    {
        if ($value instanceof Entity) {
            return $value->getErrors();
        }
        return array_filter(array_map(fn ($one) => $one instanceof Entity ? $one->getErrors() : $one, (array) $value));
    }
    public function getErrors(): array
    {
        if ($this->visited_) {
            return [];
        }
        $this->visited_ = true;
        try {
            $errors = $this->errors_;
            foreach (array_diff_key($this->fields_, $this->errors_) as $field => $value) {
                if (is_array($value) || $value instanceof Entity) {
                    $nested = array_filter(self::nestedErrors_($value));
                    if ($nested !== []) {
                        $errors[$field] = $nested;
                    }
                }
            }
        } finally {
            $this->visited_ = false;
        }
        return $errors;
    }
    public function getError(string $field): array
    {
        if (str_contains($field, '.')) {
            \TlaPhp\unsupported('getError() with a path of fields is not modelled');
        }
        if (isset($this->errors_[$field])) {
            return $this->errors_[$field];
        }
        $value = $this->fields_[$field] ?? null;
        return $value instanceof Entity || is_array($value) ? self::nestedErrors_($value) : [];
    }
    /** Without `$overwrite` a string is appended and the keys of a list replace those that exist (EntityTrait.php:1099-1125). */
    public function setErrors(array $errors, bool $overwrite = false): static
    {
        foreach ($errors as $field => $error) {
            if ($overwrite) {
                $this->errors_[$field] = (array) $error;
                continue;
            }
            $this->errors_ += [$field => []];
            if (is_string($error)) {
                $this->errors_[$field][] = $error;
            } else {
                foreach ($error as $key => $message) {
                    $this->errors_[$field][$key] = $message;
                }
            }
        }
        return $this;
    }
    public function setError(string $field, $errors, bool $overwrite = false): static
    {
        if (str_contains($field, '.')) {
            \TlaPhp\unsupported('setError() with a path of fields is not modelled');
        }
        return $this->setErrors([$field => is_string($errors) ? [$errors] : $errors], $overwrite);
    }
    public function getInvalid(): array { return $this->invalid_; }
    public function getInvalidField(string $field): mixed { return $this->invalid_[$field] ?? null; }
    public function setInvalidField(string $field, mixed $value): static { $this->invalid_[$field] = $value; return $this; }
    public function getSource(): string { return $this->source_; }
    public function setSource(string $alias): static { $this->source_ = $alias; return $this; }
    public function getVisible(): array { return array_values(array_diff([...array_keys($this->fields_), ...$this->_virtual], $this->_hidden)); }
    public function extract(array $fields, bool $onlyDirty = false): array { $values = []; foreach ($fields as $field) { if (!$onlyDirty || $this->isDirty($field)) { $values[$field] = $this->get($field); } } return $values; }
    public function raw_(): array { return $this->fields_; }
    public function toArray(): array
    {
        $values = [];
        foreach ($this->getVisible() as $field) {
            $value = $this->get($field);
            $values[$field] = match (true) { $value instanceof Entity => $value->toArray(), is_array($value) => array_map(fn ($one) => $one instanceof Entity ? $one->toArray() : $one, $value), default => $value };
        }
        return $values;
    }
    public function jsonSerialize(): array { return $this->extract($this->getVisible()); }
    public function offsetExists($offset): bool { return $this->__isset($offset); }
    public function offsetGet($offset): mixed { return $this->get($offset); }
    public function offsetSet($offset, $value): void { $this->set($offset, $value); }
    public function offsetUnset($offset): void { $this->unset($offset); }
}

class TableRegistry { public static function getTableLocator() { return \TlaPhp\Php\Container::get()->make(Locator\TableLocator::class); } }

class ResultSet extends \Cake\Collection\Collection {}

/** A rule of the application on an entity (Datasource/RuleInvoker.php:104-146): a failure is noted as `[name => message]`, or `[message]` when it has no name. */
class RuleInvoker
{
    public function __construct(private \Closure $check, private ?string $name, private array $options) {}
    public function setName(?string $name): static { if ($name) { $this->name = $name; } return $this; }
    public function setOptions(array $options): static { $this->options = $options + $this->options; return $this; }
    public function getName(): ?string { return $this->name; }
    public function __invoke($entity, array $scope): bool
    {
        $pass = ($this->check)($entity, $this->options + $scope);
        if ($pass === true) {
            return true;
        }
        $message = is_string($pass) ? $pass : ($this->options['message'] ?? 'invalid');
        if ($message instanceof \Closure) {
            $message = $message($entity, $this->options + $scope);
        }
        $entity->setError($this->options['errorField'] ?? ($this->name ?? '_rule'), $this->name ? [$this->name => $message] : [$message]);
        return false;
    }
}

/** Checks of the application on an entity, which are queries before the write. */
class RulesChecker
{
    const CREATE = 'create';
    const UPDATE = 'update';
    const DELETE = 'delete';
    private array $rules = [];
    private array $create = [];
    private array $update = [];
    private array $delete = [];
    public function __construct(private Table $table) {}
    public function __call(string $method, array $arguments) { return \TlaPhp\unsupported("RulesChecker::{$method}() is not modelled"); }
    private function invoker_(callable $rule, array|string|null $name, array $options): RuleInvoker
    {
        [$name, $options] = is_array($name) ? [null, $name] : [$name, $options];
        return $rule instanceof RuleInvoker ? $rule->setOptions($options)->setName($name) : new RuleInvoker($rule(...), $name, $options);
    }
    private function put_(string $list, callable $rule, array|string|null $name, array $options): static
    {
        $invoker = $this->invoker_($rule, $name, $options);
        if (is_string($name)) {
            array_key_exists($name, $this->{$list}) && throw new \Cake\Core\Exception\CakeException("A rule with the name `{$name}` already exists");
            $this->{$list}[$name] = $invoker;
        } else {
            $this->{$list}[] = $invoker;
        }
        return $this;
    }
    public function add(callable $rule, array|string|null $name = null, array $options = []): static { return $this->put_('rules', $rule, $name, $options); }
    public function addCreate(callable $rule, array|string|null $name = null, array $options = []): static { return $this->put_('create', $rule, $name, $options); }
    public function addUpdate(callable $rule, array|string|null $name = null, array $options = []): static { return $this->put_('update', $rule, $name, $options); }
    public function addDelete(callable $rule, array|string|null $name = null, array $options = []): static { return $this->put_('delete', $rule, $name, $options); }

    /** ORM/RulesChecker.php:57-72, ORM/Rule/IsUnique.php: a null in a field passes, a row of itself does not count. */
    public function isUnique(array $fields, array|string|null $message = null): RuleInvoker
    {
        $options = is_array($message) ? $message : ['message' => $message];
        $message = $options['message'] ?? 'This value is already in use';
        return new RuleInvoker(function ($entity) use ($fields) {
            if (!$entity->extract($fields, true) && !$entity->isNew()) {
                return true;
            }
            $conditions = [];
            foreach ($entity->extract($fields) as $field => $value) {
                if ($value === null) {
                    return true;
                }
                $conditions[$this->table->aliasField($field)] = $value;
            }
            if (!$entity->isNew()) {
                $key = $this->table->getPrimaryKey();
                $conditions['NOT'] = [$this->table->aliasField($key) => $entity->get($key)];
            }
            return !$this->table->exists($conditions);
        }, '_isUnique', ['errorField' => current($fields), 'message' => $message]);
    }
    /** ORM/RulesChecker.php:106-122, ORM/Rule/ExistsIn.php:81-140: only a field that changed is looked at; null is looked up like any value unless the column allows it. */
    public function existsIn(array|string $field, Table|Association|string $table, array|string|null $message = null): RuleInvoker
    {
        $options = is_array($message) ? $message : ['message' => $message];
        $message = $options['message'] ?? 'This value does not exist';
        $fields = (array) $field;
        count($fields) > 1 && \TlaPhp\unsupported('existsIn() with several fields is not modelled');
        $errorField = $fields[0];
        return new RuleInvoker(function ($entity) use ($fields, $table, $options) {
            $source = $this->table;
            $target = is_string($table) ? ($source->hasAssociation($table) ? $source->getAssociation($table)->getTarget() : throw new \Cake\Database\Exception\DatabaseException("ExistsIn rule for `{$fields[0]}` is invalid. `{$table}` is not associated with `" . $source::class . '`.')) : ($table instanceof Association ? $table->getTarget() : $table);
            if (!$entity->extract($fields, true)) {
                return true;
            }
            $column = $source->schema_()['columns'][$fields[0]] ?? [];
            $value = $entity->get($fields[0]);
            if ($value === null && ($column['nullable'] ?? false)) {
                return true;
            }
            return $target->exists([$target->aliasField($target->getPrimaryKey()) . ' IS' => $value]);
        }, '_existsIn', ['errorField' => $errorField, 'message' => $message]);
    }
    /** Datasource/RulesChecker.php:306-377: the rules without a mode first, every rule runs. */
    public function check($entity, string $mode, array $options = []): bool
    {
        $rules = match ($mode) {
            self::CREATE => [...array_values($this->rules), ...array_values($this->create)],
            self::UPDATE => [...array_values($this->rules), ...array_values($this->update)],
            self::DELETE => array_values($this->delete),
            default => throw new \InvalidArgumentException('Wrong checking mode: ' . $mode),
        };
        $success = true;
        foreach ($rules as $rule) {
            $success = $rule($entity, $options) && $success;
        }
        return $success;
    }
}

class Table
{
    const IS_SHARED = true;
    const NOT_MODELLED = ['getBehavior', 'behaviors', 'marshaller', 'patchEntities_', 'deleteMany_', 'subquery', 'selectQuery'];
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'setRegistryAlias', 'setConnection', 'setSchema', 'enableEntityClassAssertion', 'disableEntityClassAssertion', 'isEntityClassAssertionEnabled', 'addBehaviors',
        'removeBehavior', 'behaviors', 'getBehavior', 'associations', 'addAssociations', 'unhydratedFind', 'findAll', 'findList', 'findThreaded', 'selectQuery',
        'unhydratedSelectQuery', 'subquery', 'deleteMany', 'deleteManyOrFail', 'hasFinder', 'invokeFinder', 'marshaller', 'validateUnique', 'implementedEvents',
        'buildRules', 'getEventManager', 'setEventManager', 'dispatchEvent', 'setValidator', 'hasValidator',
    ];
    private ?string $alias_ = null;
    private ?string $table_ = null;
    private ?string $entity_ = null;
    private $key_ = null;
    private ?string $display_ = null;
    private array $associations_ = [];
    private array $behaviors_ = [];
    private ?RulesChecker $rules_ = null;

    public function __construct(array $config = [])
    {
        $class = $this::class;
        $short = substr($class, (strrpos($class, '\\') ?: -1) + 1);
        $this->alias_ = $config['alias'] ?? ($class === self::class ? null : substr($short, 0, -5));
        $this->table_ = $config['table'] ?? null;
        $this->initialize($config);
    }
    public function initialize(array $config): void {}
    public static function defaultConnectionName(): string { return 'default'; }

    public function getAlias(): string { return $this->alias_; }
    public function setAlias(string $alias): static { $this->alias_ = $alias; return $this; }
    public function getRegistryAlias(): string { return $this->alias_; }
    public function getTable(): string { return $this->table_ ??= Inflector::underscore($this->alias_); }
    public function setTable(string $table): static { $this->table_ = $table; return $this; }
    /** The types that setColumnType() gave, by column. */
    private array $types_ = [];
    public function schema_(): array
    {
        $schema = \TlaPhp\op('columns', $this->getTable()) ?? throw new \Cake\Database\Exception\DatabaseException("Cannot describe {$this->getTable()}. It has 0 columns.");
        foreach ($this->types_ as $name => $type) {
            if (isset($schema['columns'][$name])) {
                $schema['columns'][$name]['php'] = $type;
            }
        }
        return $schema;
    }
    public function getSchema(): \Cake\Database\Schema\TableSchema { return new \Cake\Database\Schema\TableSchema($this); }
    public function setType_(string $name, string $type): void { $this->types_[$name] = $type; }
    public function getPrimaryKey(): string|array { return $this->key_ ??= $this->schema_()['id'] ?? 'id'; }
    public function setPrimaryKey(string|array $key): static { if (is_array($key) && count($key) > 1) { \TlaPhp\unsupported('A key of several columns is not modelled'); } $this->key_ = is_array($key) ? $key[0] : $key; return $this; }
    public function setDisplayField($field): static { $this->display_ = is_array($field) ? $field[0] : $field; return $this; }
    /** ORM/Table.php:650-690: title, name or label, else the first string column that is not null (and not a password, token or secret), else the key. */
    public function getDisplayField(): string
    {
        if ($this->display_ !== null) {
            return $this->display_;
        }
        $columns = $this->schema_()['columns'] ?? [];
        foreach (['title', 'name', 'label'] as $field) {
            if (isset($columns[$field])) {
                return $this->display_ = $field;
            }
        }
        foreach ($columns as $name => $column) {
            if (!($column['nullable'] ?? false) && ($column['type'] ?? '') === 'string' && preg_match('/pass|token|secret/i', $name) !== 1) {
                return $this->display_ = $name;
            }
        }
        return $this->display_ = $this->getPrimaryKey();
    }
    public function fireBeforeFind_(Query\SelectQuery $query, \ArrayObject $options): void { $this->tell('beforeFind', ['query' => $query, 'options' => $options, 'primary' => true]); }
    public function aliasField(string $field): string { return str_contains($field, '.') ? $field : "{$this->alias_}.{$field}"; }
    public function getConnection(): \Cake\Database\Connection { return \Cake\Datasource\ConnectionManager::get('default'); }
    public function setEntityClass(string $name): static { $this->entity_ = class_exists($name) ? $name : "App\\Model\\Entity\\{$name}"; return $this; }
    public function getEntityClass(): string
    {
        if ($this->entity_ === null) {
            $name = 'App\\Model\\Entity\\' . Inflector::singularize($this->alias_);
            $this->entity_ = class_exists($name) ? $name : Entity::class;
        }
        return $this->entity_;
    }
    public function hasField(string $field): bool { return in_array($field, $this->schema_()['names'], true); }
    public function addBehavior(string $name, array $options = []): static
    {
        if ($name !== 'Timestamp' || $options !== []) {
            \TlaPhp\unsupported("The behavior {$name}" . ($options === [] ? '' : ' with options') . ' is not modelled');
        }
        $this->behaviors_[$name] = true;
        return $this;
    }
    public function hasBehavior(string $name): bool { return isset($this->behaviors_[$name]); }

    // Associations

    private function associate(string $kind, string $name, array $options): Association
    {
        $unknown = array_diff(array_keys($options), ['className', 'foreignKey', 'joinType', 'dependent', 'cascadeCallbacks', 'propertyName', 'conditions', 'joinTable', 'targetForeignKey', 'sort', 'saveStrategy', 'through', 'bindingKey']);
        if ($unknown !== [] || isset($options['through']) || isset($options['bindingKey'])) {
            \TlaPhp\unsupported("These options of the association {$name} are not modelled: " . implode(', ', $unknown === [] ? ['through', 'bindingKey'] : $unknown));
        }
        return $this->associations_[$name] = new Association($kind, $name, $this, $options);
    }
    public function belongsTo(string $associated, array $options = []) { return $this->associate('belongsTo', $associated, $options); }
    public function hasOne(string $associated, array $options = []) { return $this->associate('hasOne', $associated, $options); }
    public function hasMany(string $associated, array $options = []) { return $this->associate('hasMany', $associated, $options); }
    public function belongsToMany(string $associated, array $options = []) { return $this->associate('belongsToMany', $associated, $options); }
    public function hasAssociation(string $name): bool { return isset($this->associations_[$name]); }
    public function getAssociation(string $name): Association { return $this->associations_[$name] ?? throw new \InvalidArgumentException("The `{$name}` association is not defined on `{$this->alias_}`."); }
    /** @return array<string, Association> by property */
    public function associations_(): array { $made = []; foreach ($this->associations_ as $association) { $made[$association->getProperty()] = $association; } return $made; }
    public function __get(string $property) { return isset($this->associations_[$property]) ? $this->associations_[$property] : \TlaPhp\halt('PHP only warns here: Undefined property ' . $this::class . "::\${$property}"); }
    public function __isset(string $property): bool { return isset($this->associations_[$property]); }
    public function __call(string $method, array $args)
    {
        if (preg_match('/^find(?:All)?By(\w+)$/', $method, $match) === 1) {
            $fields = explode('And', $match[1]);
            if (str_contains($match[1], 'Or') && !preg_match('/^Order/', $match[1])) {
                \TlaPhp\unsupported("The finder {$method}() with Or is not modelled");
            }
            $conditions = [];
            foreach ($fields as $index => $field) {
                $conditions[$this->aliasField(Inflector::underscore($field))] = $args[$index];
            }
            return $this->find()->where($conditions);
        }
        throw new \BadMethodCallException("Unknown method `{$method}` called on `" . $this::class . '`');
    }

    // Reading

    public function query(): Query\SelectQuery { return new Query\SelectQuery($this); }
    public function find(string $type = 'all', mixed ...$args): Query\SelectQuery
    {
        $query = new Query\SelectQuery($this);
        $options = [];
        foreach ($args as $name => $value) {
            if (is_string($name) && in_array($name, ['conditions', 'contain', 'order', 'limit', 'fields', 'offset', 'page', 'group', 'having'], true)) {
                $query->{match ($name) { 'conditions' => 'where', 'order' => 'orderBy', 'fields' => 'select', 'group' => 'groupBy', default => $name }}($value);
            } else {
                $options[$name] = $value;
            }
        }
        $query->options_($options);
        return $type === 'all' ? $query : $this->callFinder($type, $query, ...$options);
    }
    public function callFinder(string $type, Query\SelectQuery $query, mixed ...$args): Query\SelectQuery
    {
        if ($type === 'list') {
            isset($args['valueSeparator']) || is_array($args['valueField'] ?? null) || is_array($args['keyField'] ?? null) ? \TlaPhp\unsupported('find(\'list\') with a list of fields is not modelled') : null;
            return $query->list_($args['keyField'] ?? $this->getPrimaryKey(), $args['valueField'] ?? $this->getDisplayField(), $args['groupField'] ?? null);
        }
        $method = 'find' . ucfirst($type);
        if (!method_exists($this, $method)) {
            throw new \BadMethodCallException("Unknown finder method `{$type}` on `" . $this::class . '`.');
        }
        return $this->{$method}($query, ...$args);
    }
    public function get(mixed $primaryKey, array|string $finder = 'all', $cache = null, $cacheKey = null, mixed ...$args)
    {
        if ($primaryKey === null) {
            throw new \Cake\Datasource\Exception\InvalidPrimaryKeyException("Record not found in table `{$this->getTable()}` with primary key `[NULL]`.");
        }
        if ($cache !== null) {
            \TlaPhp\unsupported('get() with a cache is not modelled');
        }
        $column = $this->schema_()['columns'][$this->getPrimaryKey()] ?? [];
        if (($column['type'] ?? '') === 'int' && !is_numeric($primaryKey)) {
            throw new \InvalidArgumentException(sprintf('Cannot convert value `%s` of type `%s` to int', is_scalar($primaryKey) ? $primaryKey : '', get_debug_type($primaryKey)));
        }
        return $this->find(is_array($finder) ? 'all' : $finder, ...(is_array($finder) ? $finder : $args))->where([$this->aliasField($this->getPrimaryKey()) => $primaryKey])->first()
            ?? throw new \Cake\Datasource\Exception\RecordNotFoundException("Record not found in table `{$this->getTable()}`.");
    }
    public function exists($conditions): bool { return $this->find()->select(['existing' => new \Cake\Database\Expression\FunctionExpression(['val', 1])])->where($conditions)->limit(1)->disableHydration()->toArray() !== []; }
    /** ORM/Table.php:1738-1830: the data of an array search is marshalled (accessible and validated) into the new entity, a failed save is an exception. */
    public function findOrCreate($search, callable|array|null $callback = null, array $options = [])
    {
        $options += ['atomic' => true, 'defaults' => true];
        $entity = $this->executeTransaction_(function () use ($search, $callback, $options) {
            if ($search instanceof Query\SelectQuery) {
                $query = $search;
            } elseif (is_array($search)) {
                $query = $this->find()->where($search);
            } else {
                $query = $this->find();
                $search($query);
            }
            $row = $query->first();
            if ($row !== null) {
                return $row;
            }
            $data = $search;
            if (is_array($callback) && !is_callable($callback)) {
                $data = $callback + $search;
                $callback = null;
            }
            $entity = $this->newEmptyEntity();
            if ($options['defaults'] && is_array($data)) {
                $entity = $this->patchEntity($entity, $data, ['accessibleFields' => array_fill_keys(array_keys($data), true)]);
            }
            if ($callback !== null) {
                $entity = $callback($entity) ?: $entity;
            }
            unset($options['defaults']);
            if ($this->save($entity, $options) === false) {
                throw new Exception\PersistenceFailedException($entity, ['findOrCreate']);
            }
            return $entity;
        }, $options['atomic']);
        if ($entity && $this->committed_($options['atomic'], true)) {
            $this->tell('afterSaveCommit', ['entity' => $entity, 'options' => new \ArrayObject($options)]);
        }
        return $entity;
    }

    // Values

    public static function toPhp_(mixed $value, array $column): mixed
    {
        if ($value === null) {
            return null;
        }
        return match ($column['php'] ?? $column['type']) {
            'boolean' => (bool) $value,
            'int' => (int) $value,
            'float' => (float) $value,
            'decimal' => (string) $value,
            'datetime' => new \Cake\I18n\DateTime($value),
            'date' => new \Cake\I18n\Date($value),
            'json' => json_decode($value, true),
            default => $value,
        };
    }
    private function toRow(array $values): array
    {
        $columns = $this->schema_()['columns'] ?? [];
        $row = [];
        foreach ($values as $name => $value) {
            $row[$name] = ($columns[$name]['php'] ?? '') === 'json' && !$value instanceof \Cake\Database\ExpressionInterface && $value !== null ? json_encode($value) : QueryExpression::plain($value);
        }
        return $row;
    }
    /** An entity for a row, as read. */
    public function hydrate_(array $row): Entity
    {
        $columns = $this->schema_()['columns'] ?? [];
        foreach ($row as $name => $value) {
            $row[$name] = isset($columns[$name]) ? self::toPhp_($value, $columns[$name]) : $value;
        }
        $class = $this->getEntityClass();
        return new $class($row, ['useSetters' => false, 'markClean' => true, 'markNew' => false, 'guard' => false, 'source' => $this->alias_]);
    }
    public function newEmptyEntity(): Entity { $class = $this->getEntityClass(); return new $class([], ['source' => $this->alias_]); }
    // Marshalling (ORM/Marshaller.php): validation first, then the fields that have no error, cast by the type of their column.

    public function validationDefault(\Cake\Validation\Validator $validator): \Cake\Validation\Validator { return $validator; }
    private array $validators_ = [];
    public function getValidator(?string $name = null): \Cake\Validation\Validator
    {
        $name = $name ?: 'default';
        $method = 'validation' . ucfirst($name);
        if (!method_exists($this, $method)) {
            throw new \RuntimeException(sprintf('The `%s::%s()` validation method does not exist.', $this::class, $method));
        }
        return $this->validators_[$name] ??= $this->{$method}(new \Cake\Validation\Validator());
    }
    public function newEntity(array $data, array $options = []): Entity { return $this->one_($data, $options + ['associated' => array_keys($this->associations_)]); }
    public function newEntities(array $data, array $options = []): array
    {
        $options += ['associated' => array_keys($this->associations_)];
        $made = [];
        foreach ($data as $row) {
            if (is_array($row)) {
                $made[] = $this->one_($row, $options);
            }
        }
        return $made;
    }
    public function patchEntity($entity, array $data, array $options = []): Entity { return $this->merge_($entity, $data, $options + ['associated' => array_keys($this->associations_)]); }
    public function patchEntities(iterable $entities, array $data, array $options = []): array { \TlaPhp\unsupported('patchEntities() is not modelled'); }

    private function prepare_(array $data, array $options): array
    {
        $options += ['validate' => true, 'fields' => null, 'strictFields' => false];
        if (isset($data[$this->alias_]) && is_array($data[$this->alias_])) {
            $data += $data[$this->alias_];
            unset($data[$this->alias_]);
        }
        $data = new \ArrayObject($data);
        $options = new \ArrayObject($options);
        $this->tell('beforeMarshal', ['data' => $data, 'options' => $options]);
        return [$data->getArrayCopy(), $options->getArrayCopy()];
    }
    private function validate_(array $data, string|bool|null $validator, bool $isNew, array $context): array
    {
        return $validator ? $this->getValidator($validator === true ? null : $validator)->validate($data, $isNew, $context) : [];
    }
    /** `['A', 'B' => [...], 'C.D']` as a list by association with the options of each. */
    private static function include_(array $associated): array
    {
        $include = [];
        foreach ($associated as $key => $nested) {
            [$name, $nested] = is_int($key) && is_string($nested) ? [$nested, []] : [(string) $key, (array) $nested];
            if (str_contains($name, '.')) {
                [$name, $rest] = explode('.', $name, 2);
                $nested = ['associated' => [$rest => []]] + $nested;
            }
            $include[$name] = $nested;
        }
        return $include;
    }
    private function marshalMap_(array $data, array $options, bool $isMerge): array
    {
        $columns = $this->schema_()['columns'] ?? [];
        $map = [];
        foreach ($data as $property => $value) {
            if (isset($columns[$property])) {
                $column = $columns[$property];
                $map[$property] = fn ($one) => self::marshalValue_($one, $column);
            }
        }
        foreach (self::include_($options['associated'] ?? []) as $name => $nested) {
            if (!$this->hasAssociation($name)) {
                if (!str_starts_with($name, '_')) {
                    throw new \InvalidArgumentException("Cannot marshal data for `{$name}` association. It is not associated with `{$this->alias_}`.");
                }
                continue;
            }
            $association = $this->getAssociation($name);
            $property = $association->getProperty();
            $map[$property] = $isMerge
                ? fn ($value, $entity) => $this->mergeAssociation_($entity->get($property), $association, $value, $nested)
                : fn ($value) => $this->marshalAssociation_($association, $value, $nested);
        }
        return $map;
    }
    /** The marshal() of the types of Database/Type: IntegerType.php:111, BoolType.php:112, DecimalType.php:123, FloatType.php:102, StringType.php:87, DateTimeType.php:281. */
    private static function marshalValue_(mixed $value, array $column): mixed
    {
        $type = $column['php'] ?? $column['type'];
        if (in_array($type, ['boolean', 'decimal', 'float', 'datetime', 'date'], true) && ($value === null || $value === '')) {
            return null;
        }
        return match ($type) {
            'int' => $value === '' || !is_numeric($value) ? null : (int) $value,
            'boolean' => match (is_string($value) ? strtolower(trim($value)) : $value) { true, 1, '1', 'true', 'on', 'yes' => true, false, 0, '0', 'false', 'off', 'no' => false, default => null },
            'decimal' => is_numeric($value) ? (string) $value : (is_string($value) && preg_match('/^[0-9,. ]+$/', $value) === 1 ? $value : null),
            'float' => is_numeric($value) ? (float) $value : (is_string($value) && preg_match('/^[0-9,. ]+$/', $value) === 1 ? $value : null),
            'string' => $value === null || is_array($value) ? null : (string) $value,
            'datetime' => self::marshalDate_($value, true),
            'date' => self::marshalDate_($value, false),
            default => $value,
        };
    }
    private static function marshalDate_(mixed $value, bool $withTime): mixed
    {
        $class = $withTime ? \Cake\I18n\DateTime::class : \Cake\I18n\Date::class;
        if ($value instanceof \DateTimeInterface) {
            return $value;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return new $class('@' . $value);
        }
        if (is_string($value)) {
            if (preg_match($withTime ? '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})?$/' : '/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }
            try {
                return new $class($value);
            } catch (\Throwable) {
                return null;
            }
        }
        if (!is_array($value)) {
            return null;
        }
        $value += ['year' => null, 'month' => null, 'day' => null, 'hour' => 0, 'minute' => 0, 'second' => 0];
        foreach (['year', 'month', 'day', 'hour', 'minute', 'second'] as $part) {
            if (!is_numeric($value[$part])) {
                return null;
            }
        }
        return new $class(sprintf('%d-%02d-%02d %02d:%02d:%02d', $value['year'], $value['month'], $value['day'], $value['hour'], $value['minute'], $value['second']));
    }
    public function marshalAssociation_(Association $association, mixed $value, array $options): mixed
    {
        if (!is_array($value)) {
            return null;
        }
        $target = $association->getTarget();
        $options += ['associated' => []];
        if (!$association->isMany()) {
            return $target->one_($value, $options);
        }
        if (array_key_exists('_ids', $value)) {
            \TlaPhp\unsupported('Marshalling an association with `_ids` is not modelled');
        }
        $made = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($association->kind === 'belongsToMany' && (array_key_exists('_joinData', $row) || array_key_exists($target->getPrimaryKey(), $row))) {
                \TlaPhp\unsupported('Marshalling rows of a belongsToMany with `_joinData` or a primary key is not modelled');
            }
            $made[] = $target->one_($row, $options);
        }
        return $made;
    }
    private function mergeAssociation_(mixed $original, Association $association, mixed $value, array $options): mixed
    {
        if (!$original) {
            return $this->marshalAssociation_($association, $value, $options);
        }
        if (!is_array($value)) {
            return null;
        }
        if ($association->isMany()) {
            \TlaPhp\unsupported('Merging data into a hasMany or belongsToMany that has rows is not modelled');
        }
        return $association->getTarget()->merge_($original, $value, $options + ['associated' => []]);
    }
    public function one_(array $data, array $options): Entity
    {
        [$data, $options] = $this->prepare_($data, $options);
        $entity = $this->newEmptyEntity();
        foreach ((array) ($options['accessibleFields'] ?? []) as $field => $can) {
            $entity->setAccess($field, $can);
        }
        $errors = $this->validate_($data, $options['validate'], true, ['entity' => $entity, 'fields' => $options['strictFields'] ? (array) $options['fields'] : []]);
        $map = $this->marshalMap_($data, $options, false);
        $primary = (array) $this->getPrimaryKey();
        $properties = [];
        foreach ($data as $key => $value) {
            if (!empty($errors[$key])) {
                $entity->setInvalidField((string) $key, $value);
                continue;
            }
            if ($value === '' && in_array($key, $primary, true)) {
                continue;
            }
            $properties[$key] = isset($map[$key]) ? $map[$key]($value, $entity) : $value;
        }
        if (isset($options['fields'])) {
            foreach ((array) $options['fields'] as $field) {
                if (array_key_exists($field, $properties)) {
                    $entity->set($field, $properties[$field], ['asOriginal' => true]);
                }
            }
        } else {
            $entity->patch($properties, ['asOriginal' => true]);
        }
        foreach ($properties as $field => $value) {
            if ($value instanceof Entity) {
                $entity->setDirty($field, $value->isDirty());
            }
        }
        $entity->setErrors($errors);
        $this->tell('afterMarshal', ['entity' => $entity, 'data' => new \ArrayObject($data), 'options' => new \ArrayObject($options)]);
        return $entity;
    }
    public function merge_($entity, array $data, array $options): Entity
    {
        [$data, $options] = $this->prepare_($data, $options);
        $isNew = $entity->isNew();
        $keys = $isNew ? [] : $entity->extract((array) $this->getPrimaryKey());
        foreach ((array) ($options['accessibleFields'] ?? []) as $field => $can) {
            $entity->setAccess($field, $can);
        }
        $errors = $this->validate_($data + $keys, $options['validate'], $isNew, ['entity' => $entity, 'fields' => $options['strictFields'] ? (array) $options['fields'] : []]);
        $map = $this->marshalMap_($data, $options, true);
        $properties = [];
        foreach ($data as $key => $value) {
            if (!empty($errors[$key])) {
                $entity->setInvalidField((string) $key, $value);
                continue;
            }
            $properties[$key] = isset($map[$key]) ? $map[$key]($value, $entity) : $value;
        }
        $entity->setErrors($errors);
        if (!isset($options['fields'])) {
            $entity->patch($properties);
            foreach ($properties as $field => $value) {
                if ($value instanceof Entity) {
                    $entity->setDirty($field, $value->isDirty());
                }
            }
        } else {
            foreach ((array) $options['fields'] as $field) {
                if (array_key_exists($field, $properties)) {
                    $entity->set($field, $properties[$field]);
                    if ($properties[$field] instanceof Entity) {
                        $entity->setDirty($field, $properties[$field]->isDirty());
                    }
                }
            }
        }
        $this->tell('afterMarshal', ['entity' => $entity, 'data' => new \ArrayObject($data), 'options' => new \ArrayObject($options)]);
        return $entity;
    }

    // Writing

    protected function buildRules_(): RulesChecker { return $this->rules_ ??= method_exists($this, 'buildRules') ? $this->buildRules(new RulesChecker($this)) : new RulesChecker($this); }
    public function rulesChecker(): RulesChecker { return $this->buildRules_(); }
    /** Datasource/RulesAwareTrait.php:49-79: beforeRules and afterRules around the rules. */
    public function checkRules($entity, string $operation = 'create', $options = null): bool
    {
        $options = $options instanceof \ArrayObject ? $options : new \ArrayObject((array) $options);
        $event = $this->tell('beforeRules', ['entity' => $entity, 'options' => $options, 'operation' => $operation]);
        if ($event->isStopped()) {
            return (bool) $event->getResult();
        }
        $result = $this->buildRules_()->check($entity, $operation, $options->getArrayCopy());
        $event = $this->tell('afterRules', ['entity' => $entity, 'options' => $options, 'result' => $result, 'operation' => $operation]);
        return $event->isStopped() ? (bool) $event->getResult() : $result;
    }

    /**
     * The listeners of the global manager come first, then the Timestamp behavior, then the method of the table
     * (Event/EventManager.php:353-376: global before local at equal priority; the table registers itself after initialize()).
     */
    private function tell(string $method, array $data): \Cake\Event\Event
    {
        $event = new \Cake\Event\Event("Model.{$method}", $this, $data);
        \Cake\Event\EventManager::instance()->dispatch($event);
        if (!$event->isStopped() && $method === 'beforeSave' && isset($this->behaviors_['Timestamp'])) {
            $entity = $data['entity'];
            foreach ($entity->isNew() ? ['created', 'modified'] : ['modified'] as $field) {
                if ($this->hasField($field) && !$entity->isDirty($field)) {
                    $entity->set($field, \Cake\I18n\DateTime::now());
                }
            }
        }
        if (!$event->isStopped() && method_exists($this, $method)) {
            $result = $this->{$method}($event, ...array_values($data));
            if ($result === false) {
                $event->stopPropagation();
            }
            if ($result !== null) {
                $event->setResult($result);
            }
        }
        return $event;
    }

    private function executeTransaction_(\Closure $worker, bool $atomic): mixed { return $atomic ? $this->getConnection()->transactional($worker) : $worker(); }
    private function committed_(bool $atomic, bool $primary): bool { return !$this->getConnection()->inTransaction() && ($atomic || $primary); }

    /** ORM/Table.php:2052-2090. */
    public function save($entity, array $options = []): Entity|false
    {
        $options = new \ArrayObject($options + ['atomic' => true, 'associated' => true, 'checkRules' => true, 'checkExisting' => true, '_primary' => true, '_cleanOnSuccess' => true]);
        if ($entity->hasErrors((bool) $options['associated'])) {
            return false;
        }
        if (!$entity->isNew() && !$entity->isDirty()) {
            return $entity;
        }
        $success = $this->executeTransaction_(fn () => $this->process_($entity, $options), $options['atomic']);
        if ($success) {
            if ($this->committed_($options['atomic'], $options['_primary'])) {
                $this->tell('afterSaveCommit', ['entity' => $entity, 'options' => $options]);
            }
            if ($options['atomic'] || $options['_primary']) {
                if ($options['_cleanOnSuccess']) {
                    $entity->clean();
                    $entity->setNew(false);
                }
                $entity->setSource($this->alias_);
            }
        }
        return $success;
    }
    /** ORM/Table.php:2124-2243 (_processSave, _onSaveSuccess, _insert, _update). */
    public function process_($entity, \ArrayObject $options): Entity|false
    {
        $key = $this->getPrimaryKey();
        if ($options['checkExisting'] && $entity->isNew() && $entity->has($key)) {
            $entity->setNew(!$this->exists([$this->aliasField($key) => $entity->get($key)]));
        }
        if ($options['checkRules'] && !$this->checkRules($entity, $entity->isNew() ? 'create' : 'update', $options)) {
            return false;
        }
        $event = $this->tell('beforeSave', ['entity' => $entity, 'options' => $options]);
        if ($event->isStopped()) {
            return $event->getResult() instanceof Entity ? $event->getResult() : false;
        }
        $associations = array_filter($this->associations_(), fn ($association, $property) => $entity->isDirty($property) && is_array($entity->get($property)) || $entity->get($property) instanceof Entity, ARRAY_FILTER_USE_BOTH);
        $child = ['atomic' => false, '_primary' => false] + $options->getArrayCopy();
        foreach ($associations as $property => $association) {
            if ($association->kind === 'belongsTo') {
                $other = $entity->get($property);
                if (($other->isNew() || $other->isDirty()) && $association->getTarget()->save($other, $child) === false) {
                    return false;
                }
                $entity->set($association->getForeignKey(), $other->get($association->getTarget()->getPrimaryKey()));
            }
        }
        $row = $this->toRow($entity->extract($this->schema_()['names'], true));
        $isNew = $entity->isNew();
        if ($isNew) {
            $column = $this->schema_()['columns'][$key] ?? null;
            if (!isset($row[$key]) && ($column['type'] ?? 'int') === 'string') {
                $row[$key] = \Cake\Utility\Text::uuid();
                $entity->set($key, $row[$key]);
            }
            if ($row === []) {
                return false;
            }
            $statement = $this->getConnection()->run_(\TlaPhp\Php\Db::insert($this->getTable(), [$row]));
            if (!isset($row[$key])) {
                $entity->set($key, $statement->lastInsertId());
            }
        } else {
            unset($row[$key]);
            if ($row !== []) {
                $this->getConnection()->run_(\TlaPhp\Php\Db::update($this->getTable(), $row, \TlaPhp\Php\Db::equals($key, $entity->get($key))));
            }
        }
        foreach ($associations as $property => $association) {
            if ($association->kind !== 'belongsTo' && !$association->saveFor_($entity, (array) $entity->get($property) === $entity->get($property) ? $entity->get($property) : [$entity->get($property)], $child) && $options['atomic']) {
                if ($isNew) {
                    $this->unsetKey_($entity, $key);
                }
                return false;
            }
        }
        $this->tell('afterSave', ['entity' => $entity, 'options' => $options]);
        if ($options['atomic'] && !$this->getConnection()->inTransaction()) {
            throw new Exception\RolledbackTransactionException($this::class);
        }
        if (!$options['atomic'] && !$options['_primary']) {
            $entity->clean();
            $entity->setNew(false);
            $entity->setSource($this->alias_);
        }
        return $entity;
    }
    private function unsetKey_($entity, $key): void { $entity->unset($key); $entity->setNew(true); }
    private static function fail(string $what, $entity): never { throw new Exception\PersistenceFailedException($entity, [$what]); }
    public function saveOrFail($entity, array $options = []): Entity { $saved = $this->save($entity, $options); return $saved === false ? self::fail('save', $entity) : $saved; }
    /** ORM/Table.php:2430-2500: nothing is cleaned before the whole batch is saved; after a failure the entities that were new are new again, without key. */
    private function saveMany_(iterable $entities, array $options): iterable
    {
        $options = new \ArrayObject($options + ['atomic' => true, 'checkRules' => true, '_primary' => true]);
        $options['_cleanOnSuccess'] = false;
        $isNew = [];
        $failed = null;
        $undo = function () use ($entities, &$isNew) {
            foreach ($entities as $index => $entity) {
                if ($isNew[$index] ?? false) {
                    $entity->unset($this->getPrimaryKey());
                    $entity->setNew(true);
                }
            }
        };
        try {
            $this->getConnection()->transactional(function () use ($entities, $options, &$isNew, &$failed) {
                foreach ($entities as $index => $entity) {
                    $isNew[$index] = $entity->isNew();
                    if ($this->save($entity, $options->getArrayCopy()) === false) {
                        $failed = $entity;
                        return false;
                    }
                }
            });
        } catch (\Throwable $error) {
            $undo();
            throw $error;
        }
        if ($failed !== null) {
            $undo();
            throw new Exception\PersistenceFailedException($failed, ['saveMany']);
        }
        if ($this->committed_($options['atomic'], $options['_primary'])) {
            foreach ($entities as $entity) {
                $this->tell('afterSaveCommit', ['entity' => $entity, 'options' => $options]);
                if ($options['atomic'] || $options['_primary']) {
                    $entity->clean();
                    $entity->setNew(false);
                    foreach ($entity->raw_() as $value) {
                        foreach ($value instanceof Entity ? [$value] : (is_array($value) ? $value : []) as $nested) {
                            if ($nested instanceof Entity) {
                                $nested->clean();
                                $nested->setNew(false);
                            }
                        }
                    }
                }
            }
        }
        return $entities;
    }
    public function saveMany(iterable $entities, array $options = []): iterable|false
    {
        try {
            return $this->saveMany_($entities, $options);
        } catch (Exception\PersistenceFailedException) {
            return false;
        }
    }
    public function saveManyOrFail(iterable $entities, array $options = []): iterable { return $this->saveMany_($entities, $options); }
    /** ORM/Table.php:2542-2570, 2685-2740 (_processDelete). */
    public function delete($entity, array $options = []): bool
    {
        $options = new \ArrayObject($options + ['atomic' => true, 'checkRules' => true, '_primary' => true]);
        $success = $this->executeTransaction_(function () use ($entity, $options): bool {
            if ($entity->isNew()) {
                return false;
            }
            if ($options['checkRules'] && !$this->checkRules($entity, 'delete', $options)) {
                return false;
            }
            $event = $this->tell('beforeDelete', ['entity' => $entity, 'options' => $options]);
            if ($event->isStopped()) {
                return (bool) $event->getResult();
            }
            foreach ($this->associations_ as $association) {
                $association->cascadeDelete_($entity);
            }
            $count = $this->getConnection()->run_(\TlaPhp\Php\Db::delete($this->getTable(), \TlaPhp\Php\Db::equals($this->getPrimaryKey(), $entity->get($this->getPrimaryKey()))))->rowCount();
            if ($count < 1) {
                return false;
            }
            $this->tell('afterDelete', ['entity' => $entity, 'options' => $options]);
            return true;
        }, $options['atomic']);
        if ($success && $this->committed_($options['atomic'], $options['_primary'])) {
            $this->tell('afterDeleteCommit', ['entity' => $entity, 'options' => $options]);
        }
        return $success;
    }
    public function deleteOrFail($entity, array $options = []): bool { return $this->delete($entity, $options) ?: self::fail('delete', $entity); }
    private function unaliased(mixed $node): mixed { return is_array($node) ? (($node[0] ?? null) === 'val' ? $node : (($node[0] ?? null) === 'col' && is_string($node[1]) && str_starts_with($node[1], "{$this->alias_}.") ? ['col', substr($node[1], strlen($this->alias_) + 1)] : array_map($this->unaliased(...), $node))) : $node; }
    /** Takes `['stock' => 1]`, an expression such as `stock = stock - 1`, or a list with some of these. */
    public function updateAll($fields, $conditions): int { return $this->updateStatement_($fields, QueryExpression::build($conditions))->rowCount(); }
    public function updateStatement_($fields, ?array $where): \Cake\Database\StatementInterface
    {
        if ($fields instanceof \Closure) {
            $fields = $fields(new QueryExpression());
        }
        $set = [];
        foreach (is_array($fields) ? $fields : [$fields] as $name => $value) {
            if (is_string($name)) {
                $set[$name] = $this->toRow([$name => $value])[$name];
                continue;
            }
            $node = $value instanceof \Cake\Database\ExpressionInterface ? $value->node_() : \TlaPhp\Php\Db::parse($value);
            foreach (self::assignments($node) as [$column, $new]) {
                $set[$column] = $new;
            }
        }
        return $this->getConnection()->run_(\TlaPhp\Php\Db::update($this->getTable(), $this->unaliased($set), $this->unaliased($where)));
    }
    private static function assignments(array $node): array
    {
        return match (true) {
            $node[0] === 'and' => [...self::assignments($node[1]), ...self::assignments($node[2])],
            $node[0] === 'op' && $node[1] === '=' && $node[2][0] === 'col' => [[$node[2][1], $node[3]]],
            default => \TlaPhp\unsupported('This is not understood as an assignment of updateAll()'),
        };
    }
    public function deleteAll($conditions): int { return $this->deleteStatement_(QueryExpression::build($conditions))->rowCount(); }
    public function deleteStatement_(?array $where): \Cake\Database\StatementInterface { return $this->getConnection()->run_(\TlaPhp\Php\Db::delete($this->getTable(), $this->unaliased($where))); }
    public function updateQuery(): Query\UpdateQuery { return new Query\UpdateQuery($this); }
    public function deleteQuery(): Query\DeleteQuery { return new Query\DeleteQuery($this); }
    public function insertQuery(): Query\InsertQuery { return new Query\InsertQuery($this); }
    public function loadInto($entities, array $contain) { foreach ($entities instanceof Entity ? [$entities] : $entities as $entity) { (new Query\SelectQuery($this))->contain($contain)->loadInto_([$entity]); } return $entities; }
}

class Association
{
    public readonly string $kind;
    private string $name;
    private Table $source;
    private array $options;
    public function __construct(string $kind, string $name, Table $source, array $options) { [$this->kind, $this->name, $this->source, $this->options] = [$kind, $name, $source, $options]; }
    private function with(string $option, $value): static { $this->options[$option] = $value; return $this; }
    public function setForeignKey($key): static { return $this->with('foreignKey', $key); }
    public function setJoinType(string $type): static { return $this->with('joinType', $type); }
    public function setDependent(bool $dependent): static { return $this->with('dependent', $dependent); }
    public function setClassName(string $name): static { return $this->with('className', $name); }
    public function setProperty(string $name): static { return $this->with('propertyName', $name); }
    public function setConditions($conditions): static { return $this->with('conditions', $conditions); }
    public function setSort($sort): static { return $this->with('sort', $sort); }
    public function getName(): string { return $this->name; }
    public function isMany(): bool { return in_array($this->kind, ['hasMany', 'belongsToMany'], true); }
    public function getTarget(): Table { return TableRegistry::getTableLocator()->get($this->name, isset($this->options['className']) ? ['className' => $this->options['className']] : []); }
    public function getProperty(): string { $name = Inflector::underscore($this->name); return $this->options['propertyName'] ?? ($this->isMany() ? $name : Inflector::singularize($name)); }
    public function getForeignKey(): string { return $this->options['foreignKey'] ?? Inflector::singularize(Inflector::underscore($this->kind === 'belongsTo' ? $this->name : $this->source->getAlias())) . '_id'; }
    public function getConditions() { return $this->options['conditions'] ?? []; }
    public function joinType_(): string { return strtolower($this->options['joinType'] ?? 'left') === 'inner' ? 'inner' : 'left'; }
    /** @return array{string, string, string} table, the column of the source and that of the target */
    public function junction_(): array
    {
        $names = [$this->source->getTable(), $this->getTarget()->getTable()];
        sort($names);
        return [$this->options['joinTable'] ?? implode('_', $names), $this->getForeignKey(), $this->options['targetForeignKey'] ?? Inflector::singularize(Inflector::underscore($this->name)) . '_id'];
    }
    /** The joins from the source, known by $alias, to the target. */
    public function joins_(string $alias, string $type): array
    {
        $target = $this->getTarget();
        $extra = QueryExpression::build($this->getConditions());
        if ($this->kind === 'belongsToMany') {
            [$table, $own, $other] = $this->junction_();
            return [
                [$type, [$table, "{$this->name}Join"], ['op', '=', ['col', "{$this->name}Join.{$own}"], ['col', "{$alias}.{$this->source->getPrimaryKey()}"]]],
                [$type, [$target->getTable(), $this->name], \TlaPhp\Php\Db::join('and', [['op', '=', ['col', "{$this->name}.{$target->getPrimaryKey()}"], ['col', "{$this->name}Join.{$other}"]], $extra])],
            ];
        }
        $on = $this->kind === 'belongsTo'
            ? ['op', '=', ['col', "{$this->name}.{$target->getPrimaryKey()}"], ['col', "{$alias}.{$this->getForeignKey()}"]]
            : ['op', '=', ['col', "{$this->name}.{$this->getForeignKey()}"], ['col', "{$alias}.{$this->source->getPrimaryKey()}"]];
        return [[$type, [$target->getTable(), $this->name], \TlaPhp\Php\Db::join('and', [$on, $extra])]];
    }
    /** Reads what hasMany and belongsToMany bring, in a query of their own. */
    public function load_(array $entities, ?\Closure $change, array $contain): void
    {
        $key = $this->source->getPrimaryKey();
        $ids = array_values(array_unique(array_map(fn ($entity) => $entity->get($key), $entities)));
        if ($ids === []) {
            return;
        }
        $target = $this->getTarget();
        $query = $target->find()->where($this->getConditions())->contain($contain);
        if (isset($this->options['sort'])) {
            $query->orderBy($this->options['sort']);
        }
        if ($this->kind === 'belongsToMany') {
            [$table, $own, $other] = $this->junction_();
            $query->join_([['inner', [$table, "{$this->name}Join"], ['op', '=', ['col', "{$this->name}Join.{$other}"], ['col', "{$this->name}.{$target->getPrimaryKey()}"]]]], [[['col', "{$this->name}Join.{$own}"], '_owner'], ...array_map(fn ($column) => [['col', "{$this->name}Join.{$column}"], "_jd_{$column}"], \TlaPhp\op('columns', $table)['names'])]);
            $query->where(["{$this->name}Join.{$own} IN" => $ids]);
        } else {
            $query->where([$target->aliasField($this->getForeignKey()) . ' IN' => $ids]);
        }
        if ($change !== null) {
            $query = $change($query) ?? $query;
        }
        $found = [];
        foreach ($query->all() as $one) {
            $owner = $one->get($this->kind === 'belongsToMany' ? '_owner' : $this->getForeignKey());
            if ($this->kind === 'belongsToMany') {
                $one->unset('_owner');
                $schema = \TlaPhp\op('columns', $table);
                $joined = [];
                foreach ($schema['names'] as $column) {
                    $joined[$column] = Table::toPhp_($one->get("_jd_{$column}"), $schema['columns'][$column] ?? ['type' => 'string']);
                    $one->unset("_jd_{$column}");
                }
                $one->set('_joinData', new Entity($joined, ['markClean' => true, 'markNew' => false, 'useSetters' => false, 'source' => Inflector::camelize($table)]), ['setter' => false]);
                $one->setDirty('_joinData', false);
            }
            $found[$owner][] = $one;
        }
        foreach ($entities as $entity) {
            $entity->set($this->getProperty(), $found[$entity->get($key)] ?? []);
            $entity->setDirty($this->getProperty(), false);
        }
    }
    public function saveFor_($entity, array $others, array $options): bool
    {
        $target = $this->getTarget();
        $id = $entity->get($this->source->getPrimaryKey());
        foreach ($others as $other) {
            if ($this->kind === 'belongsToMany') {
                if (($other->isNew() || $other->isDirty()) && $target->save($other, ['atomic' => false, '_primary' => false] + $options) === false) {
                    return false;
                }
                [$table, $own, $foreign] = $this->junction_();
                $row = [$own => $id, $foreign => $other->get($target->getPrimaryKey())];
                $tests = \TlaPhp\Php\Db::join('and', [\TlaPhp\Php\Db::equals($own, $row[$own]), \TlaPhp\Php\Db::equals($foreign, $row[$foreign])]);
                if ($this->source->getConnection()->run_(\TlaPhp\Php\Db::select($table, null, ['where' => $tests]))->rowCount() === 0) {
                    $this->source->getConnection()->run_(\TlaPhp\Php\Db::insert($table, [$row]));
                }
                continue;
            }
            $other->set($this->getForeignKey(), $id, ['guard' => false]);
            if (($other->isNew() || $other->isDirty()) && $target->save($other, ['atomic' => false, '_primary' => false] + $options) === false) {
                return false;
            }
        }
        if (($this->options['saveStrategy'] ?? 'append') === 'replace' || $this->kind === 'belongsToMany' && !$entity->isNew()) {
            \TlaPhp\unsupported("Replacing the {$this->name} of an entity that exists is not modelled");
        }
        return true;
    }
    public function cascadeDelete_($entity): void
    {
        $id = $entity->get($this->source->getPrimaryKey());
        if ($this->kind === 'belongsToMany') {
            [$table, $own] = $this->junction_();
            $this->source->getConnection()->run_(\TlaPhp\Php\Db::delete($table, \TlaPhp\Php\Db::equals($own, $id)));
        } elseif ($this->kind !== 'belongsTo' && ($this->options['dependent'] ?? false)) {
            if ($this->options['cascadeCallbacks'] ?? false) {
                foreach ($this->getTarget()->find()->where([$this->getTarget()->aliasField($this->getForeignKey()) => $id])->all() as $other) {
                    $this->getTarget()->delete($other, ['atomic' => false]);
                }
            } else {
                $this->getTarget()->deleteAll([$this->getForeignKey() => $id]);
            }
        }
    }
    private function persisted_($entity, array $targets): void
    {
        $entity->isNew() && throw new \InvalidArgumentException('Source entity needs to be persisted before links can be created or removed.');
        foreach ($targets as $target) {
            $target->isNew() && throw new \InvalidArgumentException('Cannot link entities that have not been persisted yet.');
        }
    }
    /** BelongsToMany: a row of the junction table for each (kept in the property of the entity too). Other kinds: refused. */
    public function link($entity, array $targetEntities, array $options = []): bool
    {
        $this->persisted_($entity, $targetEntities);
        $this->kind === 'belongsToMany' || \TlaPhp\unsupported("link() of a {$this->kind} is not modelled");
        [$table, $own, $foreign] = $this->junction_();
        $connection = $this->source->getConnection();
        foreach ($targetEntities as $other) {
            $row = [$own => $entity->get($this->source->getPrimaryKey()), $foreign => $other->get($this->getTarget()->getPrimaryKey())];
            $tests = \TlaPhp\Php\Db::join('and', [\TlaPhp\Php\Db::equals($own, $row[$own]), \TlaPhp\Php\Db::equals($foreign, $row[$foreign])]);
            if ($connection->run_(\TlaPhp\Php\Db::select($table, null, ['where' => $tests]))->rowCount() === 0) {
                $connection->run_(\TlaPhp\Php\Db::insert($table, [$row]));
            }
        }
        $entity->set($this->getProperty(), [...($entity->get($this->getProperty()) ?? []), ...$targetEntities]);
        $entity->setDirty($this->getProperty(), false);
        return true;
    }
    public function unlink($entity, array $targetEntities, bool|array $options = true): void
    {
        $this->persisted_($entity, $targetEntities);
        $this->kind === 'belongsToMany' || \TlaPhp\unsupported("unlink() of a {$this->kind} is not modelled");
        [$table, $own, $foreign] = $this->junction_();
        $ids = [];
        foreach ($targetEntities as $other) {
            $ids[] = $other->get($this->getTarget()->getPrimaryKey());
            $this->source->getConnection()->run_(\TlaPhp\Php\Db::delete($table, \TlaPhp\Php\Db::join('and', [\TlaPhp\Php\Db::equals($own, $entity->get($this->source->getPrimaryKey())), \TlaPhp\Php\Db::equals($foreign, end($ids))])));
        }
        if ($options === true || ($options['cleanProperty'] ?? true)) {
            $key = $this->getTarget()->getPrimaryKey();
            $entity->set($this->getProperty(), array_values(array_filter($entity->get($this->getProperty()) ?? [], fn ($one) => !in_array($one->get($key), $ids, true))));
            $entity->setDirty($this->getProperty(), false);
        }
    }
    public function replaceLinks($entity, array $targetEntities, array $options = []): bool { return \TlaPhp\unsupported('replaceLinks() is not modelled'); }
    /** Orders->Items->find() and the like. */
    public function __call(string $method, array $arguments) { return $this->getTarget()->{$method}(...$arguments); }
}
}

namespace Cake\Database\Schema {
class TableSchema
{
    private \Cake\ORM\Table $table;
    public function __construct($table, array $columns = []) { $this->table = $table instanceof \Cake\ORM\Table ? $table : \TlaPhp\unsupported('A TableSchema that is not of a table is not modelled'); }
    public function name(): string { return $this->table->getTable(); }
    public function columns(): array { return $this->table->schema_()['names']; }
    public function hasColumn(string $name): bool { return in_array($name, $this->columns(), true); }
    /** TableSchema::setColumnType() ignores a column that is not there. */
    public function setColumnType(string $name, string $type): static
    {
        $this->table->setType_($name, match ($type) {
            'json' => 'json', 'boolean' => 'boolean', 'integer', 'biginteger', 'smallinteger', 'tinyinteger' => 'int', 'float' => 'float', 'decimal' => 'decimal',
            'datetime', 'timestamp' => 'datetime', 'date' => 'date', 'string', 'text', 'char', 'uuid' => 'string',
            default => \TlaPhp\unsupported("The type {$type} of the column {$name} is not modelled"),
        });
        return $this;
    }
}
}

namespace Cake\ORM\Query {

use Cake\Database\Expression\QueryExpression;
use Cake\ORM\Entity;

class SelectQuery implements \IteratorAggregate, \Countable, \JsonSerializable
{
    const NOT_MODELLED = ['formatResults', 'mapReduce', 'cache', 'union', 'unionAll', 'with', 'window', 'modifier', 'notMatching', 'applyOptions', 'selectAllExcept', 'subquery'];
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'setResult', 'cache', 'isEagerLoaded', 'eagerLoaded', 'aliasField', 'aliasFields', 'mapReduce', 'getMapReducers', 'formatResults', 'getResultFormatters',
        'getOptions', 'applyOptions', 'selectAlso', 'selectAllExcept', 'setEagerLoader', 'getEagerLoader', 'getContain', 'clearContain', 'notMatching', 'cleanCopy',
        'clearResult', 'counter', 'isHydrationEnabled', 'projectAs', 'getDtoClass', 'isDtoProjectionEnabled', 'sql', 'resultSetFactory', 'disableAutoAliasing',
        'disableAutoFields', 'isAutoFieldsEnabled', 'addDefaultTypes', 'setRepository', 'andHaving', 'window', 'union', 'unionAll', 'intersect', 'intersectAll', 'except',
        'exceptAll', 'decorateResults', 'getResultDecorators', 'enableBufferedResults', 'disableBufferedResults', 'isBufferedResultsEnabled', 'setSelectTypeMap',
        'getSelectTypeMap', 'disableResultsCasting', 'enableResultsCasting', 'isResultsCastingEnabled', 'setConnectionRole', 'useReadRole', 'useWriteRole',
        'setConnection', 'getConnection', 'getConnectionRole', 'getDriver', 'execute', 'rowCountAndClose', 'traverse', 'traverseParts', 'with', 'optimizerHint',
        'modifier', 'from', 'join', 'removeJoin', 'whereNotInList', 'whereNotInListOrNull', 'identifier', 'comment', 'type', 'clause', 'traverseExpressions', 'bind',
        'getValueBinder', 'setValueBinder', 'setTypeMap', 'getTypeMap', 'setDefaultTypes', 'getDefaultTypes',
    ];
    private \Cake\ORM\Table $table;
    private array $columns = [];
    private bool $isAll = true;
    private bool $isDistinct = false;
    private array $joins = [];
    private array $extra = [];
    private array $where = [];
    private array $group = [];
    private array $having = [];
    private array $order = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private ?string $lock = null;
    private array $contain = [];
    private bool $isHydrated = true;
    private ?array $list = null;
    private ?\Cake\ORM\ResultSet $results = null;

    public function __construct($table) { $this->table = $table; }
    public function getRepository() { return $this->table; }
    private function change(): static { $this->results = null; return $this; }
    /** @var array<string, \Cake\Database\Expression\FunctionExpression> */
    private array $typed = [];
    public function select($fields = [], bool $overwrite = false): static
    {
        $this->columns = $overwrite ? [] : $this->columns;
        if ($fields instanceof \Closure) {
            $fields = $fields($this);
        }
        foreach ($fields instanceof \Cake\ORM\Table ? [] : (is_array($fields) ? $fields : [$fields]) as $alias => $field) {
            $node = $field instanceof \Cake\Database\ExpressionInterface ? $field->node_() : \TlaPhp\Php\Db::parse($field);
            $name = is_string($alias) ? $alias : (is_string($field) ? $field : \TlaPhp\unsupported('An expression in select() needs a name'));
            $this->columns[$name] = $node;
            if ($field instanceof \Cake\Database\Expression\FunctionExpression) {
                $this->typed[str_replace('.', '__', $name)] = $field;
            }
        }
        $this->isAll = $fields instanceof \Cake\ORM\Table || ($this->isAll && $this->columns === []);
        return $this->change();
    }
    public function enableAutoFields(bool $value = true): static { $this->isAll = $value; return $this->change(); }
    public function distinct($on = [], bool $overwrite = false): static { $this->isDistinct = $on === [] || $on === true ? true : \TlaPhp\unsupported('distinct() on fields is not modelled'); return $this->change(); }
    public function func() { return new \Cake\Database\FunctionsBuilder(); }
    public function newExpr($rawExpression = null) { return new QueryExpression($rawExpression ?? []); }
    public function expr($rawExpression = null) { return new QueryExpression($rawExpression ?? []); }
    public function where($conditions = null, array $types = [], bool $overwrite = false): static
    {
        $this->where = $overwrite ? [] : $this->where;
        $this->where[] = $conditions instanceof \Closure ? QueryExpression::build($conditions(new QueryExpression(), $this)) : QueryExpression::build($conditions);
        return $this->change();
    }
    public function andWhere($conditions, array $types = []): static { return $this->where($conditions); }
    public function whereInList(string $field, array $values, array $options = []): static { return $values === [] && ($options['allowEmpty'] ?? false) ? $this->where('1 = 0') : $this->where(["{$field} IN" => $values]); }
    public function whereNull($fields): static { foreach ((array) $fields as $field) { $this->where(["{$field} IS" => null]); } return $this; }
    public function whereNotNull($fields): static { foreach ((array) $fields as $field) { $this->where(["{$field} IS NOT" => null]); } return $this; }
    public function orderBy($fields, bool $overwrite = false): static
    {
        $this->order = $overwrite ? [] : $this->order;
        foreach ((array) $fields as $field => $direction) {
            $this->order = [...$this->order, ...\TlaPhp\sql('order', is_int($field) ? $direction : "{$field} {$direction}", [])];
        }
        return $this->change();
    }
    public function order($fields, bool $overwrite = false): static { return $this->orderBy($fields, $overwrite); }
    public function orderByAsc($field): static { return $this->orderBy([$field => 'ASC']); }
    public function orderByDesc($field): static { return $this->orderBy([$field => 'DESC']); }
    public function orderAsc($field): static { return $this->orderByAsc($field); }
    public function orderDesc($field): static { return $this->orderByDesc($field); }
    public function groupBy($fields, bool $overwrite = false): static { foreach ((array) $fields as $field) { $this->group[] = ['col', $field]; } return $this->change(); }
    public function group($fields, bool $overwrite = false): static { return $this->groupBy($fields); }
    public function having($conditions = null, array $types = [], bool $overwrite = false): static { $this->having[] = QueryExpression::build($conditions); return $this->change(); }
    public function limit($limit): static { $this->limit = $limit; return $this->change(); }
    public function offset($offset): static { $this->offset = $offset; return $this->change(); }
    public function page(int $num, ?int $limit = null): static { $this->limit = $limit ?? $this->limit ?? 25; $this->offset = ($num - 1) * $this->limit; return $this->change(); }
    /** The usual way to lock rows: `->epilog('FOR UPDATE')`. */
    public function epilog($expression = null): static
    {
        $this->lock = match (strtoupper(trim((string) $expression))) { '' => null, 'FOR UPDATE' => 'update', 'FOR UPDATE SKIP LOCKED' => 'update skip', 'FOR UPDATE NOWAIT' => 'update nowait', 'FOR SHARE', 'LOCK IN SHARE MODE' => 'share', default => \TlaPhp\unsupported("epilog('{$expression}') is not modelled") };
        return $this->change();
    }
    public function disableHydration(): static { $this->isHydrated = false; return $this->change(); }
    public function enableHydration(bool $enable = true): static { $this->isHydrated = $enable; return $this->change(); }
    public function find(string $finder, mixed ...$args): static { return $this->table->callFinder($finder, $this, ...$args); }
    public function list_(string $key, string $value, ?string $group = null): static { $this->list = [$key, $value, $group]; return $this; }
    private array $options_ = [];
    private bool $beforeFindFired_ = false;
    public function options_(array $options): static { $this->options_ = $options; return $this; }
    /** Once per query that runs; count() runs it on a copy (ORM/Query/SelectQuery.php:1581-1593). */
    public function triggerBeforeFind(): void
    {
        if (!$this->beforeFindFired_) {
            $this->beforeFindFired_ = true;
            $this->table->fireBeforeFind_($this, new \ArrayObject($this->options_));
        }
    }

    public function innerJoin($table, $conditions = [], array $types = []): static { return $this->plainJoin('inner', $table, $conditions); }
    public function leftJoin($table, $conditions = [], array $types = []): static { return $this->plainJoin('left', $table, $conditions); }
    public function rightJoin($table, $conditions = [], array $types = []): static { return $this->plainJoin('right', $table, $conditions); }
    private function plainJoin(string $type, $table, $conditions): static { foreach ((array) $table as $alias => $name) { $this->joins[] = [$type, [$name, is_string($alias) ? $alias : $name], QueryExpression::build($conditions)]; } return $this->change(); }
    public function join_(array $joins, array $columns): static { $this->joins = [...$this->joins, ...$joins]; $this->extra = [...$this->extra, ...$columns]; return $this; }
    private function through(string $path, string $type, ?callable $builder, bool $isDistinct): static
    {
        $table = $this->table;
        $alias = $table->getAlias();
        foreach (explode('.', $path) as $name) {
            $association = $table->getAssociation($name);
            $this->joins = [...$this->joins, ...$association->joins_($alias, $type)];
            $table = $association->getTarget();
            $alias = $name;
        }
        if ($builder !== null) {
            $inner = $builder(new self($table));
            $this->where = [...$this->where, ...$inner->where];
        }
        if ($isDistinct) {
            $table = $this->table;
            foreach (explode('.', $path) as $name) {
                $table = $table->getAssociation($name)->getTarget();
                $this->matching_[$name] = $table;
            }
        }
        return $this->change();
    }
    private array $matching_ = [];
    public function matching(string $assoc, ?callable $builder = null): static { return $this->through($assoc, 'inner', $builder, true); }
    public function innerJoinWith(string $assoc, ?callable $builder = null): static { return $this->through($assoc, 'inner', $builder, false); }
    public function leftJoinWith(string $assoc, ?callable $builder = null): static { return $this->through($assoc, 'left', $builder, false); }

    public function contain($associations, $override = false): static
    {
        if ($override instanceof \Closure) {
            $associations = [$associations => $override];
        }
        foreach ((array) $associations as $name => $value) {
            [$name, $inner] = is_int($name) ? [$value, []] : [$name, $value];
            $parts = explode('.', $name, 2);
            $at = &$this->contain[$parts[0]];
            $at ??= ['contain' => [], 'change' => null];
            if (isset($parts[1])) {
                $at['contain'][$parts[1]] = $inner;
            } elseif ($inner instanceof \Closure) {
                $at['change'] = $inner;
            } else {
                $at['contain'] = [...$at['contain'], ...self::named((array) $inner)];
            }
            unset($at);
        }
        return $this->change();
    }
    private static function named(array $contain): array { $made = []; foreach ($contain as $name => $value) { if (is_int($name)) { $made[$value] = []; } else { $made[$name] = $value; } } return $made; }

    /** What belongsTo and hasOne contain is joined to the same query, at every depth. */
    private function joined(\Cake\ORM\Table $table, string $alias, array $contain, array &$joins): array
    {
        $loaded = [];
        foreach ($contain as $name => $wanted) {
            $wanted = is_array($wanted) && array_key_exists('change', $wanted) ? $wanted : ['contain' => is_array($wanted) ? self::named($wanted) : [], 'change' => $wanted instanceof \Closure ? $wanted : null];
            $association = $table->getAssociation(explode('.', $name)[0]);
            if (str_contains($name, '.')) {
                $wanted = ['contain' => [explode('.', $name, 2)[1] => $wanted['change'] ?? $wanted['contain']], 'change' => null];
            }
            $children = [];
            if (!$association->isMany()) {
                if ($wanted['change'] !== null) {
                    \TlaPhp\unsupported("contain() with a function for {$name}, which is joined, is not modelled");
                }
                $joins = [...$joins, ...$association->joins_($alias, $association->joinType_())];
                $children = $this->joined($association->getTarget(), $association->getName(), $wanted['contain'], $joins);
            }
            $loaded[] = [$association, $wanted, $children];
        }
        return $loaded;
    }
    public function statement_(?array $columns = null, ?array $joins = null): array
    {
        $isBare = $columns === null && $this->columns !== [];
        return \TlaPhp\Php\Db::select($this->table->getTable(), $this->table->getAlias(), [
            'distinct' => $this->isDistinct, 'columns' => $columns ?? ($isBare ? array_map(fn ($node) => [$node, null], array_values($this->columns)) : [[['*', $this->table->getAlias()], null]]),
            'joins' => $joins ?? $this->joins, 'where' => \TlaPhp\Php\Db::join('and', $this->where), 'group' => $this->group, 'having' => \TlaPhp\Php\Db::join('and', $this->having), 'order' => $this->order,
            'limit' => \TlaPhp\Php\Db::count($this->limit), 'offset' => \TlaPhp\Php\Db::count($this->offset), 'lock' => $this->lock,
        ]);
    }
    private static function names(\Cake\ORM\Table $table): array { return $table->schema_()['names']; }

    private function read(): array
    {
        $alias = $this->table->getAlias();
        $joins = $this->joins;
        $loaded = $this->joined($this->table, $alias, $this->contain, $joins);
        $columns = [];
        foreach ($this->isAll ? self::names($this->table) : [] as $name) {
            $columns[] = [['col', "{$alias}.{$name}"], "{$alias}__{$name}"];
        }
        foreach ($this->columns as $name => $node) {
            $columns[] = [$node, str_starts_with($name, "{$alias}.") ? "{$alias}__" . substr($name, strlen($alias) + 1) : str_replace('.', '__', $name)];
        }
        $add = function (array $loaded) use (&$add, &$columns): void {
            foreach ($loaded as [$association, , $children]) {
                if (!$association->isMany()) {
                    foreach (self::names($association->getTarget()) as $name) {
                        $columns[] = [['col', "{$association->getName()}.{$name}"], "{$association->getName()}__{$name}"];
                    }
                    $add($children);
                }
            }
        };
        $add($loaded);
        foreach ($this->matching_ as $name => $table) {
            foreach (self::names($table) as $column) {
                $columns[] = [['col', "{$name}.{$column}"], "_m_{$name}__{$column}"];
            }
        }
        $rows = $this->table->getConnection()->perform_('statement', $this->statement_([...$columns, ...$this->extra], $joins));
        $made = [];
        foreach ($rows as $row) {
            foreach ($this->typed as $name => $function) {
                if (array_key_exists($name, $row)) {
                    $row[$name] = $function->cast_($row[$name]);
                }
            }
            $made[] = $this->shape($this->table, $alias, $row, $loaded, true);
        }
        $this->loadMany($made, $loaded);
        return $made;
    }
    private function shape(\Cake\ORM\Table $table, string $alias, array $row, array $loaded, bool $isRoot): Entity|array|null
    {
        $own = [];
        foreach ($row as $name => $value) {
            [$prefix, $field] = str_contains($name, '__') ? explode('__', $name, 2) : [$isRoot ? $alias : '', $name];
            if ($prefix === $alias) {
                $own[$field] = $value;
            }
        }
        if (!$isRoot && ($own[$table->getPrimaryKey()] ?? null) === null) {
            return null;
        }
        $entity = $table->hydrate_($own);
        if ($isRoot && $this->matching_ !== []) {
            $matched = [];
            foreach ($this->matching_ as $name => $target) {
                $fields = [];
                foreach ($row as $column => $value) {
                    if (str_starts_with($column, "_m_{$name}__")) {
                        $fields[substr($column, strlen("_m_{$name}__"))] = $value;
                    }
                }
                $matched[$name] = $target->hydrate_($fields);
            }
            $entity->set('_matchingData', $matched, ['setter' => false]);
            $entity->setDirty('_matchingData', false);
        }
        foreach ($loaded as [$association, , $children]) {
            if (!$association->isMany()) {
                $entity->set($association->getProperty(), $this->shape($association->getTarget(), $association->getName(), $row, $children, false), ['setter' => false]);
                $entity->setDirty($association->getProperty(), false);
            }
        }
        return $entity;
    }
    private function loadMany(array $entities, array $loaded): void
    {
        foreach ($loaded as [$association, $wanted, $children]) {
            if ($association->isMany()) {
                $association->load_($entities, $wanted['change'], $wanted['contain']);
            } else {
                $this->loadMany(array_values(array_filter(array_map(fn ($entity) => $entity->get($association->getProperty()), $entities))), $children);
            }
        }
    }
    public function loadInto_(array $entities): void
    {
        $joins = [];
        foreach ($this->joined($this->table, $this->table->getAlias(), $this->contain, $joins) as [$association, $wanted]) {
            if (!$association->isMany()) {
                \TlaPhp\unsupported('loadInto() of a belongsTo or hasOne is not modelled');
            }
            $association->load_($entities, $wanted['change'], $wanted['contain']);
        }
    }

    public function all(): \Cake\ORM\ResultSet
    {
        if ($this->results === null) {
            $this->triggerBeforeFind();
            $entities = $this->read();
            if ($this->list !== null) {
                $made = [];
                foreach ($entities as $entity) {
                    if ($this->list[2] === null) {
                        $made[$entity->get($this->list[0])] = $entity->get($this->list[1]);
                    } else {
                        $made[$entity->get($this->list[2])][$entity->get($this->list[0])] = $entity->get($this->list[1]);
                    }
                }
                $entities = $made;
            } elseif (!$this->isHydrated) {
                $entities = array_map(self::toPlain(...), $entities);
            }
            $this->results = new \Cake\ORM\ResultSet($entities);
        }
        return $this->results;
    }
    private static function toPlain(Entity $entity): array { return array_map(fn ($value) => $value instanceof Entity ? self::toPlain($value) : (is_array($value) ? array_map(fn ($one) => $one instanceof Entity ? self::toPlain($one) : $one, $value) : $value), $entity->raw_()); }
    public function toArray(): array { return $this->all()->toArray(); }
    public function toList(): array { return $this->all()->toList(); }
    public function getIterator(): \Traversable { return $this->all()->getIterator(); }
    public function jsonSerialize(): mixed { return $this->all(); }
    public function first() { if ($this->results !== null) { return $this->results->first(); } $this->limit = 1; return $this->all()->first(); }
    public function firstOrFail() { return $this->first() ?? throw new \Cake\Datasource\Exception\RecordNotFoundException("Record not found in table `{$this->table->getTable()}`."); }
    public function count(): int
    {
        if ($this->group !== [] || $this->isDistinct || $this->having !== []) {
            // Cake counts the rows of the query. It gives each column a name of its own.
            $query = clone $this;
            $query->triggerBeforeFind();
            $joins = $query->joins;
            $query->joined($query->table, $query->table->getAlias(), $query->contain, $joins);
            $columns = $query->columns === [] ? null : array_map(fn ($name, $node) => [$node, is_string($name) ? $name : "column_{$name}"], array_keys($query->columns), $query->columns);
            return $query->table->getConnection()->perform_('statement', \TlaPhp\Php\Db::select($query->statement_($columns, $joins), 'count_source', ['columns' => [[['fn', 'count', [['*']], false], 'count']]]))[0]['count'];
        }
        $query = clone $this;
        $query->triggerBeforeFind();
        $joins = $query->joins;
        $query->joined($query->table, $query->table->getAlias(), $query->contain, $joins);
        return $query->table->getConnection()->perform_('statement', ['columns' => [[['fn', 'count', [['*']], false], 'count']], 'order' => [], 'limit' => null, 'offset' => null, 'lock' => null] + $query->statement_(null, $joins))[0]['count'];
    }
    /** The methods of collections run the query first. */
    public function __call(string $method, array $arguments)
    {
        if (!method_exists(\Cake\Collection\Collection::class, $method)) {
            throw new \BadMethodCallException("Method `{$method}` does not exist on `Cake\\ORM\\Query\\SelectQuery`.");
        }
        return $this->all()->{$method}(...$arguments);
    }
}
}

namespace Cake\ORM\Query {
use Cake\Database\Expression\QueryExpression;

/** `$table->updateQuery()->set([...])->where([...])->execute()`: the statement, as the connection gives it (rowCount() is rows changed). */
class UpdateQuery
{
    private array $fields = [];
    private array $where = [];
    public function __construct(private \Cake\ORM\Table $table) {}
    public function set($key, $value = null, array $types = []): static
    {
        if ($key instanceof \Closure) {
            $key = $key(new QueryExpression());
        }
        $this->fields = [...$this->fields, ...(is_array($key) ? $key : (is_string($key) && $value !== null ? [$key => $value] : [$key]))];
        return $this;
    }
    public function where($conditions = null, array $types = [], bool $overwrite = false): static { $this->where = $overwrite ? [] : $this->where; $this->where[] = $conditions instanceof \Closure ? $conditions(new QueryExpression()) : $conditions; return $this; }
    public function execute(): \Cake\Database\StatementInterface { return $this->table->updateStatement_($this->fields, \TlaPhp\Php\Db::join('and', array_map(QueryExpression::build(...), $this->where))); }
}
class DeleteQuery
{
    private array $where = [];
    public function __construct(private \Cake\ORM\Table $table) {}
    public function where($conditions = null, array $types = [], bool $overwrite = false): static { $this->where = $overwrite ? [] : $this->where; $this->where[] = $conditions instanceof \Closure ? $conditions(new QueryExpression()) : $conditions; return $this; }
    public function execute(): \Cake\Database\StatementInterface { return $this->table->deleteStatement_(\TlaPhp\Php\Db::join('and', array_map(QueryExpression::build(...), $this->where))); }
}
class InsertQuery
{
    private array $columns = [];
    private array $rows = [];
    public function __construct(private \Cake\ORM\Table $table) {}
    public function insert(array $columns, array $types = []): static { $this->columns = $columns; return $this; }
    public function values($values): static { is_array($values) || \TlaPhp\unsupported('insertQuery()->values() of something that is not a list is not modelled'); $this->rows[] = $values; return $this; }
    public function execute(): \Cake\Database\StatementInterface
    {
        $last = null;
        foreach ($this->rows as $row) {
            $last = $this->table->getConnection()->insert($this->table->getTable(), $row);
        }
        return $last ?? \TlaPhp\unsupported('insertQuery() without values is not modelled');
    }
}
}

namespace Cake\ORM\Locator {
class TableLocator
{
    const IS_SHARED = true;
    private array $tables = [];
    public function get(string $alias, array $options = []): \Cake\ORM\Table
    {
        if (!isset($this->tables[$alias])) {
            $class = $options['className'] ?? $alias;
            $class = class_exists($class) ? $class : "App\\Model\\Table\\{$class}Table";
            $made = class_exists($class) ? \TlaPhp\Php\Container::get()->make($class) : new \Cake\ORM\Table(['alias' => $alias]);
            // The same class under another name is another table object.
            $this->tables[$alias] = $made->getAlias() === $alias ? $made : new $class(['alias' => $alias]);
        }
        return $this->tables[$alias];
    }
    public function exists(string $alias): bool { return isset($this->tables[$alias]); }
    public function clear(): void { $this->tables = []; }
}
trait LocatorAwareTrait
{
    protected ?string $defaultTable = null;
    public function getTableLocator() { return \Cake\ORM\TableRegistry::getTableLocator(); }
    public function fetchTable(?string $alias = null, array $options = []): \Cake\ORM\Table { return $this->getTableLocator()->get($alias ?? $this->defaultTable, $options); }
}
}

namespace Migrations {
class AbstractMigration
{
    public bool $autoId = true;
    public function table(string $tableName, array $options = []): Table { return new Table($tableName, $options); }
    public function execute(string $sql, array $params = []) { \TlaPhp\unsupported('execute() in a migration is not modelled'); }
}
class BaseMigration extends AbstractMigration {}
class Table
{
    private string $name;
    private ?string $id = null;
    private ?string $collation = null;
    private array $columns = [];
    private array $unique = [];
    private array $foreign = [];
    public function __construct(string $name, array $options)
    {
        $this->name = $name;
        $this->collation = $options['collation'] ?? null;
        $id = $options['id'] ?? true;
        if ($id !== false && !isset($options['primary_key'])) {
            $this->id = is_string($id) ? $id : 'id';
            $this->columns[$this->id] = ['type' => 'int', 'nullable' => false, 'default' => null, 'unsigned' => false, 'scale' => 0];
        }
        $key = (array) ($options['primary_key'] ?? []);
        $this->id = count($key) === 1 ? $key[0] : $this->id;
        if (count($key) > 1) {
            $this->unique[] = $key;
        }
    }
    public function addColumn($columnName, $type = null, array $options = []): static
    {
        $default = $options['default'] ?? null;
        $this->columns[$columnName] = [
            'type' => match ($type) {
                'integer', 'biginteger', 'smallinteger', 'tinyinteger', 'boolean' => 'int',
                'string', 'text', 'char', 'uuid', 'json', 'enum' => 'string',
                'decimal' => 'decimal', 'float', 'double' => 'float', 'datetime', 'timestamp' => 'datetime', 'date' => 'date',
                default => \TlaPhp\unsupported("The column type {$type} is not modelled"),
            },
            'php' => match ($type) { 'boolean' => 'boolean', 'json' => 'json', default => null },
            'nullable' => $options['null'] ?? false, 'unsigned' => ($options['signed'] ?? true) === false, 'scale' => $options['scale'] ?? 0,
            'default' => $default === 'CURRENT_TIMESTAMP' ? ['now'] : (is_bool($default) ? (int) $default : $default),
        ] + self::measure((string) $type, $options) + \TlaPhp\column_size('longtext', null, $options['collation'] ?? $this->collation ?? null);
        return $this;
    }
    /** The room of the column. A limit chooses the type of integers and texts. */
    private static function measure(string $type, array $options): array
    {
        $limit = $options['limit'] ?? $options['length'] ?? null;
        $of = function (array $sizes, string $default) use ($limit): string {
            foreach ($limit === null ? [] : $sizes as $sql => $size) {
                if ((int) $limit >= $size) {
                    return $sql;
                }
            }
            return $default;
        };
        return match ($type) {
            'integer' => \TlaPhp\column_size($of(['bigint' => PHP_INT_MAX, 'int' => 4294967295, 'mediumint' => 16777215, 'smallint' => 65535, 'tinyint' => 255], 'int')),
            'text' => \TlaPhp\column_size($of(['longtext' => 4294967295, 'mediumtext' => 16777215, 'text' => 65535, 'tinytext' => 255], 'text')),
            'char' => \TlaPhp\column_size('char', $limit ?? 255),
            'uuid' => \TlaPhp\column_size('char', 36),
            'decimal' => \TlaPhp\column_size('decimal', $options['precision'] ?? 10),
            'enum' => isset($options['values']) ? ['allowed' => array_values(is_array($options['values']) ? $options['values'] : array_map(trim(...), explode(',', $options['values'])))] : [],
            default => \TlaPhp\column_size($type, $limit),
        };
    }
    public function addTimestamps($createdAt = 'created', $updatedAt = 'updated'): static { return $this->addColumn($createdAt, 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])->addColumn($updatedAt, 'timestamp', ['null' => true]); }
    public function addPrimaryKey($columns): static { $columns = (array) $columns; $this->id = count($columns) === 1 ? $columns[0] : null; return $this; }
    public function addIndex($columns, array $options = []): static { if ($options['unique'] ?? false) { $this->unique[] = (array) $columns; } return $this; }
    public function addForeignKey($columns, $referencedTable = null, $referencedColumns = 'id', array $options = []): static
    {
        $this->foreign[] = ['column' => is_array($columns) ? $columns[0] : $columns, 'table' => $referencedTable, 'on' => is_array($referencedColumns) ? $referencedColumns[0] : $referencedColumns, 'delete' => match (strtoupper(str_replace('_', ' ', $options['delete'] ?? ''))) { 'CASCADE' => 'cascade', 'SET NULL' => 'set null', default => 'restrict' }];
        return $this;
    }
    public function create(): void { \TlaPhp\op('declare', $this->name, $this->columns, $this->id, $this->unique, $this->foreign); }
    public function update(): void { $known = \TlaPhp\op('columns', $this->name); unset($this->columns['id']); \TlaPhp\op('declare', $this->name, $this->columns, $known['id'], $this->unique, $this->foreign); }
    public function save(): void { \TlaPhp\op('columns', $this->name) === null ? $this->create() : $this->update(); }
}
class ModelledMigrations
{
    public static function run(): void
    {
        foreach (\TlaPhp\migrations('config/Migrations') as $migration) {
            $problem = \TlaPhp\attempt(fn () => method_exists($migration, 'change') ? $migration->change() : $migration->up(), true);
            if ($problem !== null) {
                \TlaPhp\note("WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: {$problem}");
            }
        }
    }
}
}
namespace Phinx\Migration { class AbstractMigration extends \Migrations\AbstractMigration {} }
