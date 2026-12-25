<?php

declare(strict_types=1);

namespace TlaPhp;

use TlaPhp\Check\CoverageNode;
use TlaPhp\Check\StateCodec;
use TlaPhp\Php\Run\Budget;
use TlaPhp\Php\Run\Deprecations;
use TlaPhp\Php\Run\SymfonyContainer;
use TlaPhp\Php\Run\World\Database;
use TlaPhp\Php\Run\World\Describe;
use TlaPhp\Php\Run\World\Names;
use TlaPhp\Php\Run\World\Sql;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\Values;

/**
 * The program that a check runs in, when that is not the command line. For the time of the check PHP is set as it was when
 * the program started, so that nothing that the program chose changes the answer; then the program gets its own settings back.
 */
final class Host
{
    /** What the names of settings begin with that change what functions give back, or how they fail. */
    private const array SETTINGS = ['precision', 'serialize_precision', 'bcmath.', 'mbstring.', 'iconv.', 'internal_encoding', 'input_encoding', 'output_encoding', 'default_charset', 'arg_separator.', 'unserialize_', 'date.', 'pcre.', 'assert.', 'zend.assertions', 'zend.exception_', 'intl.'];

    /** What a check keeps in static properties while it runs. Another one may start in the middle of it, in an autoloader or a callback. */
    public const array STATE = [
        Budget::class => ['seconds', 'started', 'group'],
        CoverageNode::class => ['isShort'],
        Database::class => ['notes'],
        Deprecations::class => ['tokens'],
        Describe::class => ['isExact'],
        Names::class => ['isStrict'],
        SetValue::class => ['maxSize'],
        Sql::class => ['isPostgres'],
        StateCodec::class => ['options'],
        SymfonyContainer::class => ['made'],
        Values::class => ['isTerse'],
    ];

    private const array CATEGORIES = [LC_COLLATE, LC_CTYPE, LC_MONETARY, LC_NUMERIC, LC_TIME];

    /** @var array<string, mixed> what swap() puts in place, by what it is */
    private array $other;

    private function __construct()
    {
        $this->other = ['level' => E_ALL, 'settings' => [], 'statics' => []];
        foreach (ini_get_all(null, true) ?: [] as $name => ['global_value' => $first, 'local_value' => $now, 'access' => $access]) {
            // Without a pattern: the program may have set limits for those.
            if ($first !== $now && ($access & INI_USER) !== 0 && array_filter(self::SETTINGS, static fn (string $start) => str_starts_with($name, $start)) !== []) {
                $this->other['settings'][$name] = (string) $first;
            }
        }
        // The interpreter sets it for itself.
        $this->other['settings']['zend.exception_ignore_args'] = '1';
        $this->other['zone'] = get_cfg_var('date.timezone') ?: 'UTC';
        $this->other['locale'] = array_fill_keys(self::CATEGORIES, ['C']);
        $this->other['locale'][LC_CTYPE] = ['C.UTF-8', 'C'];
        $this->other['texts'] = function_exists('mb_internal_encoding') ? ['mb_language' => 'neutral', 'mb_internal_encoding' => get_cfg_var('internal_encoding') ?: get_cfg_var('default_charset') ?: 'UTF-8', 'mb_detect_order' => ['ASCII', 'UTF-8'], 'mb_substitute_character' => 0x3F] : [];
        foreach (self::STATE as $class => $names) {
            foreach ($names as $name) {
                $this->other['statics'][$class][$name] = (new \ReflectionProperty($class, $name))->getDefaultValue();
            }
        }
    }

    /**
     * Runs a check, and leaves nothing of it behind in the program.
     *
     * @template T
     * @param string|null $memory the limit for its time, or null for that of the program
     * @param (\Closure(string): void)|null $onProgress of the program: it runs with the settings of the program
     * @param \Closure((\Closure(string): void)|null): T $check
     * @return T
     */
    public static function run(?string $memory, ?\Closure $onProgress, \Closure $check): mixed
    {
        $host = new self();
        $limit = (string) ini_get('memory_limit');
        $before = null;
        $before = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$before, $host): bool {
            if (!str_starts_with($file, __DIR__ . DIRECTORY_SEPARATOR) && !str_contains($file, 'nikic' . DIRECTORY_SEPARATOR . 'php-parser')) {
                return $host->forward($before, $level, $message, $file, $line); // an autoloader of the program, for example
            }
            if ((error_reporting() & $level) === 0 || in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
                return true;
            }
            // Something is wrong with TLA-PHP itself, so its answer may be wrong too.
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        $host->swap();
        try {
            if ($memory !== null) {
                @ini_set('memory_limit', $memory);
            }
            return $check($onProgress === null ? null : static function (string $line) use ($host, $onProgress): void {
                $host->swap();
                try {
                    $onProgress($line);
                } finally {
                    $host->swap();
                }
            });
        } finally {
            $host->swap();
            restore_error_handler();
            self::setMemory($limit);
        }
    }

    /**
     * An error of the code of the program, as if no check was running.
     *
     * @return bool whether PHP has nothing more to say about it
     */
    private function forward(?callable $handler, int $level, string $message, string $file, int $line): bool
    {
        $now = error_reporting(); // less than all of them behind an @
        $this->swap();
        $own = error_reporting();
        error_reporting($own & $now);
        try {
            return $handler === null ? ($own & $now & $level) === 0 : $handler($level, $message, $file, $line) !== false;
        } finally {
            error_reporting($own);
            $this->swap();
        }
    }

    /** Puts the other values in place, and keeps those that were there. */
    private function swap(): void
    {
        $new = $this->other;
        $this->other['level'] = error_reporting($new['level']);
        foreach ($new['settings'] as $name => $value) {
            $this->other['settings'][$name] = (string) ini_get($name);
            @ini_set($name, $value);
        }
        $this->other['zone'] = date_default_timezone_get();
        date_default_timezone_set($new['zone']);
        foreach ($new['locale'] as $category => $names) {
            $this->other['locale'][$category] = [(string) setlocale($category, '0')];
            setlocale($category, $names);
        }
        foreach ($new['texts'] as $function => $value) {
            $this->other['texts'][$function] = $function();
            $function($value);
        }
        foreach ($new['statics'] as $class => $values) {
            foreach ($values as $name => $value) {
                $property = new \ReflectionProperty($class, $name);
                $this->other['statics'][$class][$name] = $property->getValue();
                $property->setValue(null, $value);
            }
        }
    }

    private static function setMemory(string $limit): void
    {
        if ((string) ini_get('memory_limit') === $limit || @ini_set('memory_limit', $limit) !== false) {
            return;
        }
        // States refer to each other, so they are still there.
        gc_collect_cycles();
        gc_mem_caches();
        if (@ini_set('memory_limit', $limit) === false) {
            // More is in use than the program may have. This is the lowest limit that PHP accepts.
            ini_set('memory_limit', (string) memory_get_usage(true));
        }
    }
}
