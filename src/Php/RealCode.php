<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Php\Run\Program;

/** What a scenario without App can do when a stand-in of the framework refuses something: run on the real code, where the application has it. */
final class RealCode
{
    private const string SERVICES = 'TlaPhp\\Php\\Container';

    public static function advise(Program $program, PhpSourceError $error): PhpSourceError
    {
        $calls = $program->isWhole || !self::isAboutStandIn($program, $error) ? null : self::findCalls($program->getRoot());
        return $calls === null ? $error : new PhpSourceError(
            rtrim($error->reason, '.') . ". The scenario runs on stand-ins for the framework, since it does not use App. The same can be run on the real code of vendor/: take `App \$app` (TlaPhp\\Php\\App) as a parameter, and call {$calls}",
            $error->phpFile,
            $error->phpLine,
            $error->getExitCode(),
            $error->standIn,
        );
    }

    private static function isAboutStandIn(Program $program, PhpSourceError $error): bool
    {
        if ($error->getExitCode() !== 255) {
            return false;
        }
        if ($error->standIn === self::SERVICES || $error->standIn === null) {
            return preg_match('/#\[Bind\(|^The attribute #\[|needs itself to be built|cannot be built here/', $error->reason) === 1;
        }
        // What another server answers has to be said in both.
        return $program->isFrameworkName($error->standIn) && !str_contains($error->reason, ' answers: ');
    }

    /** The methods of App that work in this project, or null when it is no application with its packages. */
    private static function findCalls(string $root): ?string
    {
        $isWhole = match (true) {
            is_dir("{$root}/vendor/laravel/framework") => is_file("{$root}/bootstrap/app.php"),
            is_dir("{$root}/vendor/symfony/http-kernel") => is_file("{$root}/config/bundles.php") || is_file("{$root}/src/Kernel.php"),
            default => null,
        };
        if ($isWhole !== null) {
            return $isWhole ? '$app->service(...), $app->command(...) or $app->post(...)' : null;
        }
        // Another framework is reached by its own files.
        $hasPage = is_file("{$root}/vendor/autoload.php") && array_filter(['public', 'web', 'www', 'webroot', 'htdocs'], static fn (string $directory) => is_file("{$root}/{$directory}/index.php")) !== [];
        return $hasPage ? '$app->post(...) or $app->command(...)' : null;
    }
}
