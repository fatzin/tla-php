<?php

declare(strict_types=1);

/*
 * A program that uses TLA-PHP in the middle of its own work, with settings of its own.
 * php program.php <what>: prints one line of JSON at the end, and nothing else may be printed.
 */

use TlaPhp\Api\InvalidOptions;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Api\SpecificationOptions;
use TlaPhp\Tla;

[, $what, $detail] = $argv + [2 => ''];
$loader = require __DIR__ . '/../../../vendor/autoload.php';
const VOUCHER = __DIR__ . '/Voucher.php';
const DIE_HARD = __DIR__ . '/../check/DieHard.tla';

/** @return array<string, mixed> all that a check could leave behind */
function look(): array
{
    $handler = set_error_handler(null);
    restore_error_handler();
    $exceptions = set_exception_handler(null);
    restore_exception_handler();
    return [
        'settings' => ini_get_all(null, false), 'level' => error_reporting(), 'zone' => date_default_timezone_get(), 'locale' => setlocale(LC_ALL, '0'),
        'directory' => getcwd(), 'mask' => umask(), 'loaders' => array_map(spl_object_id(...), array_filter(array_map(static fn (mixed $loader) => is_array($loader) ? $loader[0] : $loader, spl_autoload_functions()), is_object(...))),
        'handler' => $handler instanceof Closure ? spl_object_id($handler) : null, 'exceptions' => $exceptions instanceof Closure ? spl_object_id($exceptions) : null, 'collects' => gc_enabled(), 'buffers' => ob_get_level(),
        'signals' => function_exists('pcntl_signal_get_handler') ? [pcntl_async_signals(), pcntl_signal_get_handler(SIGINT) instanceof Closure, pcntl_signal_get_handler(SIGCHLD)] : null,
        'texts' => [mb_internal_encoding(), mb_substitute_character(), mb_language(), mb_detect_order()], 'wrappers' => stream_get_wrappers(), 'errors' => libxml_use_internal_errors(), 'environment' => getenv(), 'includes' => get_include_path(),
    ];
}

/** What a program with other habits has changed when it calls. */
function useOwnSettings(): void
{
    define('OF_THE_HOST', 'a constant');
    function of_the_host(): void
    {
    }
    error_reporting(0);
    foreach (['precision' => '3', 'serialize_precision' => '2', 'bcmath.scale' => '7', 'memory_limit' => '700M', 'zend.exception_ignore_args' => '0', 'default_charset' => 'ISO-8859-1', 'pcre.backtrack_limit' => '10', 'pcre.jit' => '0'] as $name => $value) {
        ini_set($name, $value);
    }
    date_default_timezone_set('Asia/Tokyo');
    setlocale(LC_ALL, 'pt_BR.UTF-8', 'de_DE.UTF-8', 'POSIX');
    mb_internal_encoding('ISO-8859-1');
    mb_substitute_character(0x2A);
    umask(0o077);
    set_error_handler(static fn (int $level, string $message) => throw new ErrorException("The handler of the program was called: {$message}"));
    set_exception_handler(static fn (Throwable $error) => print $error->getMessage());
    if (function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static fn () => null);
    }
}

/** @return list<string> the report of each kind of check */
function checkAll(): array
{
    $said = [];
    foreach ([VOUCHER, __DIR__ . '/../php/Account.php', __DIR__ . '/../php/Conditions.php', __DIR__ . '/../php-objects/Subscription.php', __DIR__ . '/nope.php'] as $file) {
        $report = Tla::checkPhp($file);
        array_push($said, $report->verdict->value, $report->text, $report->toJson());
    }
    $report = Tla::checkSpecification(DIE_HARD, new SpecificationOptions(seed: 1));
    return [...$said, $report->verdict->value, $report->toJson()];
}

$answer = match ($what) {
    'plain' => checkAll(),
    // The same answers, and everything is as it was.
    'own-settings' => (static function (): array {
        useOwnSettings();
        mt_srand(7);
        $random = mt_rand();
        mt_srand(7);
        look();
        $before = look();
        $said = checkAll();
        try {
            Tla::checkPhp(__DIR__ . '/../php/Account.php', new PhpOptions(crashes: 1));
            throw new LogicException('That option is for scenarios');
        } catch (InvalidOptions) {
        }
        $after = look();
        $random === mt_rand() || throw new LogicException('The random numbers go on in another place');
        restore_error_handler();
        foreach ($before as $name => $value) {
            $value === $after[$name] || throw new LogicException("{$name} changed: " . json_encode([$value, $after[$name]], JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        return $said;
    })(),
    // A check in the autoloader of the program, when the other one needs a class for the first time.
    'inside' => (static function () use ($loader, $detail): array {
        $inner = null;
        spl_autoload_register(static function (string $class) use ($loader, $detail, &$inner): void {
            if ($class === $detail && $inner === null) {
                $inner = '';
                $loader->loadClass($class);
                $inner = Tla::checkPhp(VOUCHER, new PhpOptions(database: 'postgres', maxSeconds: 60))->toJson() . Tla::checkSpecification(DIE_HARD, new SpecificationOptions(seed: 1, maxSetSize: 50))->toJson();
            }
        }, true, true);
        return [Tla::checkPhp(VOUCHER)->toJson(), $inner];
    })(),
    // An autoloader of the program that has errors of its own.
    'noisy' => (static function () use ($loader, $detail): array {
        $seen = [];
        date_default_timezone_set('Asia/Tokyo');
        error_reporting($detail === 'silent' ? 0 : E_ALL & ~E_USER_NOTICE);
        if ($detail !== 'silent') {
            set_error_handler(static function (int $level, string $message) use (&$seen): bool {
                $seen[] = [$message, error_reporting(), date_default_timezone_get()];
                return true;
            });
        }
        spl_autoload_register(static function (string $class): void {
            if ($class === 'TlaPhp\\Php\\Run\\World\\Explorer') {
                trigger_error('a warning', E_USER_WARNING);
                @trigger_error('a silent warning', E_USER_WARNING);
                trigger_error('a notice', E_USER_NOTICE);
            }
        }, true, true);
        return [Tla::checkPhp(VOUCHER)->text, $seen];
    })(),
    'one-after-the-other' => [
        Tla::checkPhp(VOUCHER)->toJson(),
        Tla::checkPhp(VOUCHER, new PhpOptions(database: 'postgres', maxSeconds: 60))->toJson() . Tla::checkSpecification(DIE_HARD, new SpecificationOptions(seed: 1, maxSetSize: 50))->toJson(),
    ],
    // What the program does at its end must not be done by the workers too.
    'workers' => (static function (): array {
        register_shutdown_function(static fn () => print "end\n");
        return [Tla::checkSpecification(__DIR__ . '/Grid.tla', new SpecificationOptions(seed: 1, workers: 2))->toJson(), Tla::checkSpecification(__DIR__ . '/Grid.tla', new SpecificationOptions(seed: 1))->toJson()];
    })(),
};
echo json_encode($answer, JSON_THROW_ON_ERROR), "\n";
