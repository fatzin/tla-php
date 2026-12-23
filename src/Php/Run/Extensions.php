<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What reflection says of the extensions of PHP. PHP itself knows what is in each of them. */
final class Extensions
{
    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function describe(string $what, string $name): mixed
    {
        $isKnown = extension_loaded($name) && $this->interpreter->natives->call('extension_loaded', [$name], false) === true;
        if ($what === 'name') {
            return $isKnown ? (new \ReflectionExtension($name))->getName() : (extension_loaded($name) ? throw $this->interpreter->unsupported("The extension {$name} is not modelled") : null);
        }
        $extension = new \ReflectionExtension($name);
        return match ($what) {
            'version' => $extension->getVersion(),
            'functions' => array_keys($extension->getFunctions()),
            'constants' => $extension->getConstants(),
            'classes' => $extension->getClassNames(),
            'dependencies' => $extension->getDependencies(),
            'is_persistent' => $extension->isPersistent(),
            'is_temporary' => $extension->isTemporary(),
            'settings' => $this->listSettings($extension),
            'info' => $this->needSettings($extension, $this->readInfo(...)),
            'text' => $this->writeText($extension),
            default => throw new \LogicException($what),
        };
    }

    /** @return array<string, ?string> */
    private function listSettings(\ReflectionExtension $extension): array
    {
        $settings = [];
        foreach ($extension->getINIEntries() as $name => $value) {
            $own = $this->interpreter->settings()->get($name);
            $settings[$name] = $own === false || ($own === '' && $value === null) ? null : $own;
        }
        return $settings;
    }

    /** Its text shows the settings, and those of the program may be others than those of PHP. */
    private function writeText(\ReflectionExtension $extension): string
    {
        $text = (string) $extension;
        foreach ($this->listSettings($extension) as $name => $value) {
            $first = $this->interpreter->settings()->findFirst($name);
            $lines = "    Current = '{$value}'\n" . ((string) $first === (string) $value ? '' : "      Default = '{$first}'\n");
            $text = (string) preg_replace_callback('/(^    Entry \[ ' . preg_quote($name, '/') . ' <[A-Z,]*> \]\n)  *Current = \'.*?\'\n(?: *Default = \'.*?\'\n)?(?=    \}\n)/ms', static fn (array $match) => "{$match[1]}  {$lines}", $text);
        }
        return $text;
    }

    private function readInfo(\ReflectionExtension $extension): string
    {
        ob_start();
        $extension->info();
        return (string) ob_get_clean();
    }

    /** @param \Closure(\ReflectionExtension): string $read */
    private function needSettings(\ReflectionExtension $extension, \Closure $read): string
    {
        foreach ($this->listSettings($extension) as $name => $value) {
            if ((string) $value !== (string) $extension->getINIEntries()[$name]) {
                throw $this->interpreter->unsupported("Information on the extension {$extension->getName()} with other settings than those of PHP is not modelled");
            }
        }
        return $read($extension);
    }
}
