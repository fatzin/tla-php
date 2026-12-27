<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What a program on the command line can ask about the PHP that runs it. */
final class Installation
{
    public const array FUNCTIONS = ['phpinfo' => true, 'phpcredits' => true, 'get_loaded_extensions' => true, 'get_extension_funcs' => true, 'getrusage' => true, 'sys_getloadavg' => true, 'dl' => true, 'debug_zval_dump' => true, 'request_parse_body' => true];

    /** @param array<int, mixed> $args */
    public static function call(Interpreter $interpreter, string $name, array $args): mixed
    {
        switch ($name) {
            case 'phpinfo':
                return self::inform($interpreter, $args[0] ?? INFO_ALL);
            case 'phpcredits':
                $interpreter->output .= self::credit($interpreter, $args[0] ?? CREDITS_ALL);
                return true;
            case 'get_loaded_extensions':
                return array_values(array_filter(get_loaded_extensions($args[0] ?? false), static fn (string $extension) => ($args[0] ?? false) || $interpreter->natives->call('extension_loaded', [$extension], false)));
            case 'get_extension_funcs':
                return strtolower($args[0]) === 'zend' || $interpreter->natives->call('extension_loaded', [$args[0]], false) ? get_extension_funcs($args[0]) : false;
            case 'request_parse_body':
                return $interpreter->request->parse($interpreter, $args[0] ?? null);
            case 'getrusage':
                return getrusage($args[0] ?? 0);
            case 'sys_getloadavg':
                return sys_getloadavg();
            case 'dl':
                return self::load($interpreter, $args[0]);
        }
        foreach ($args as $value) {
            if ($value !== null && !is_bool($value) && !is_int($value) && !is_float($value)) {
                throw $interpreter->unsupported('debug_zval_dump() of a value that PHP counts the uses of is not modelled');
            }
            $interpreter->output .= $interpreter->dumper->dump($value);
        }
        return null;
    }

    private static function load(Interpreter $interpreter, string $file): bool
    {
        $said = match (true) {
            !$interpreter->settings()->isOn('enable_dl') => "Dynamically loaded extensions aren't enabled",
            strlen($file) >= PHP_MAXPATHLEN => 'Filename exceeds the maximum allowed length of ' . PHP_MAXPATHLEN . ' characters',
            str_contains($file, '/') => 'Temporary module name should contain only filename',
            default => throw $interpreter->unsupported('dl() of an extension is not modelled'),
        };
        $interpreter->warn("dl(): {$said}");
        return false;
    }

    private static function credit(Interpreter $interpreter, int $flags): string
    {
        if ($interpreter->isRequest) {
            throw $interpreter->unsupported('phpcredits() for a page is not modelled');
        }
        ob_start();
        phpcredits($flags);
        return (string) ob_get_clean();
    }

    private static function inform(Interpreter $interpreter, int $flags): bool
    {
        if ($interpreter->program->isWhole && !$interpreter->isCommandLine) {
            $interpreter->notes['phpinfo() says nothing of how PHP was built'] = true;
            return true;
        }
        if (($flags & ~(INFO_VARIABLES | INFO_CREDITS | INFO_LICENSE)) !== 0 || $interpreter->isRequest) {
            throw $interpreter->unsupported('phpinfo() about how PHP was built and set up is not modelled');
        }
        $interpreter->output .= "phpinfo()\n";
        if (($flags & INFO_VARIABLES) !== 0) {
            $interpreter->output .= "\nPHP Variables\n\nVariable => Value\n";
            foreach (['_REQUEST', '_GET', '_POST', '_FILES', '_COOKIE', '_SERVER', '_ENV'] as $name) {
                $interpreter->bringGlobal($name);
                $values = $interpreter->globals->vars[$name] ?? null;
                foreach (is_array($values) ? $values : [] as $key => $value) {
                    $interpreter->output .= "\${$name}['{$key}'] => " . (is_array($value) ? $interpreter->dumper->print($value) : $interpreter->toString($value)) . "\n";
                }
            }
        }
        if (($flags & INFO_CREDITS) !== 0) {
            $interpreter->output .= "\n\n _______________________________________________________________________\n\n" . self::credit($interpreter, CREDITS_ALL & ~CREDITS_FULLPAGE);
        }
        if (($flags & INFO_LICENSE) !== 0) {
            ob_start();
            phpinfo(INFO_LICENSE);
            $interpreter->output .= substr((string) ob_get_clean(), strlen("phpinfo()\n"));
        }
        return true;
    }
}
