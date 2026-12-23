<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use TlaPhp\Php\PhpSourceError;

/** Finds the container that Symfony wrote for the application: it holds the routes, the listeners, the security and the services as they really are. */
final class SymfonyContainer
{
    /** What the container is made from. */
    private const array SOURCES = ['src', 'config', 'composer.lock', '.env', '.env.local'];

    /** @return array{string, string, string, string, bool, string} its file, its class, its directory, its environment, whether it is for debugging, and the class of the kernel */
    public static function find(Interpreter $interpreter): array
    {
        $root = $interpreter->program->getRoot();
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
        if ($found === null) {
            throw new PhpSourceError('The container of the application is not there, and it says which routes, listeners and services there are. Build it with: APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup', ...[...$interpreter->where(), 14]);
        }
        [$file, $namespace, $class] = $found;
        $environment = basename(dirname($file));
        $isDebug = str_ends_with($class, 'DebugContainer');
        $kernel = str_replace('_', '\\', substr($class, 0, -strlen(ucfirst($environment) . ($isDebug ? 'Debug' : '') . 'Container')));
        $changed = self::findChange($root, (int) filemtime($file));
        if ($changed !== null) {
            $interpreter->notes["The container in var/cache/{$environment} is older than {$changed}: build it again when services, routes or attributes changed (APP_ENV={$environment} php bin/console cache:clear)"] = true;
        }
        $directory = dirname($file) . "/{$namespace}";
        return ["{$directory}/{$class}.php", "{$namespace}\\{$class}", $directory, $environment, $isDebug, $kernel];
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
