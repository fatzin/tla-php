<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Stmt;
use TlaPhp\Php\PhpSourceError;

/** Finds the container that Symfony wrote for the application: it holds the routes, the listeners, the security and the services as they really are. */
final class SymfonyContainer
{
    private const string BUILD = 'APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup';
    /** What the container is made from. */
    private const array SOURCES = ['src', 'config', 'composer.lock', '.env', '.env.local'];

    /** @return array{string, string, string, string, bool, string} its file, its class, its directory, its environment, whether it is for debugging, and the class of the kernel */
    public static function find(Interpreter $interpreter): array
    {
        $root = $interpreter->program->getRoot();
        [$file, $namespace, $class] = self::locate($root) ?? throw new PhpSourceError('The container of the application is not there, and it says which routes, listeners and services there are. Build it with: ' . self::BUILD, ...[...$interpreter->where(), 14]);
        $environment = basename(dirname($file));
        $isDebug = str_ends_with($class, 'DebugContainer');
        $kernel = str_replace('_', '\\', substr($class, 0, -strlen(ucfirst($environment) . ($isDebug ? 'Debug' : '') . 'Container')));
        $changed = self::findChange($root, (int) filemtime($file));
        if ($changed !== null) {
            $interpreter->notes[self::tellChange($environment, $changed)] = true;
        }
        $directory = dirname($file) . "/{$namespace}";
        return ["{$directory}/{$class}.php", "{$namespace}\\{$class}", $directory, $environment, $isDebug, $kernel];
    }

    private static function tellChange(string $environment, string $changed): string
    {
        return "The container in var/cache/{$environment} is older than {$changed}: "
            . ($changed === 'composer.lock' ? 'after the installation of TLA-PHP alone that changes nothing, and after that of other packages' : 'when services, routes or attributes changed')
            . " build it again (APP_ENV={$environment} php bin/console cache:clear)";
    }

    /** What `tla doctor` says of the container, which only requests to the whole application need. */
    public static function describe(string $root): string
    {
        $found = self::locate($root);
        if ($found === null) {
            return 'not built, so routes cannot be checked yet, only classes. Build it with: ' . self::BUILD;
        }
        $environment = basename(dirname($found[0]));
        $changed = self::findChange($root, (int) filemtime($found[0]));
        return match (true) {
            str_ends_with($found[2], 'DebugContainer') => "that of {$environment}, with the tools for debugging in every request, which is slower and has more steps. Better: " . self::BUILD,
            $changed !== null && $changed !== 'composer.lock' => self::tellChange($environment, $changed),
            default => "that of {$environment}",
        };
    }

    /** @return array{string, string, string}|null its file, and the namespace and the class in it */
    private static function locate(string $root): ?array
    {
        $found = null;
        foreach (['prod', '*'] as $environment) {
            foreach ([...glob("{$root}/var/cache/{$environment}/*Container.php") ?: [], ...glob("{$root}/var/build/{$environment}/*Container.php") ?: []] as $file) {
                if (preg_match('/return new \\\\(Container\w+)\\\\(\w+)\(/', (string) file_get_contents($file), $match) === 1 && ($found === null || filemtime($file) > filemtime($found[0]))) {
                    $found = [$file, $match[1], $match[2]];
                }
            }
            if ($found !== null) {
                break;
            }
        }
        return $found;
    }

    /**
     * Has the container make another class than the one that it was built with.
     *
     * @return string|null why it cannot
     */
    public static function replace(Interpreter $interpreter, string $directory, string $wanted, string $given): ?string
    {
        $program = $interpreter->program;
        $class = $program->find($wanted);
        if ($class === null) {
            return "The class {$wanted} of #[Bind] was not found";
        }
        $isInterface = $class->node instanceof Stmt\Interface_;
        $made = self::$made[$directory] ??= self::readMade($directory);
        $names = isset($made[strtolower($class->name)]) ? [$class->name] : [];
        if ($isInterface) {
            // The container has the class that is behind an interface, and not the interface.
            $names = array_values(array_filter($made, static fn (string $name) => $program->isOwn($name) && $program->find($name)?->isA($class->name) === true));
        }
        if (count($names) !== 1) {
            return $names === []
                ? "#[Bind({$class->name}::class, ...)] does not reach a request: the container of the application makes no such object with `new`" . ($isInterface ? ' of a class of your own' : '') . '. Bind the class of the application that uses it, or say with $app->http() in boot() what another server answers'
                : "#[Bind({$class->name}::class, ...)] does not say which service a request gets: the container makes " . implode(' and ', $names) . '. Bind that class by its name';
        }
        $interpreter->givenClasses[$names[0]] = [$directory, ltrim($given, '\\')];
        return null;
    }

    /** @var array<string, array<string, string>> the classes that a container makes with `new`, by directory */
    private static array $made = [];

    /** @return array<string, string> */
    private static function readMade(string $directory): array
    {
        $made = [];
        foreach (glob("{$directory}/*.php") ?: [] as $file) {
            preg_match_all('/\bnew \\\\([\w\\\\]+)\(/', (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $name) {
                $made[strtolower($name)] = $name;
            }
        }
        return $made;
    }

    /** What is another text when the application may have other tables. */
    public static function getFingerprint(Interpreter $interpreter): string
    {
        $root = $interpreter->program->getRoot();
        return Shelf::fingerprint([self::find($interpreter)[0], "{$root}/composer.lock", ...array_map(static fn (string $source) => "{$root}/{$source}", self::SOURCES)]);
    }

    private static function findChange(string $root, int $built): ?string
    {
        foreach (self::SOURCES as $source) {
            $path = "{$root}/{$source}";
            if (is_file($path) && filemtime($path) > $built) {
                return $source;
            }
            if (is_dir($path)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file instanceof \SplFileInfo && $file->getMTime() > $built) {
                        return substr($file->getPathname(), strlen($root) + 1);
                    }
                }
            }
        }
        return null;
    }
}
