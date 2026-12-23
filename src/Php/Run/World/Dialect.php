<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/**
 * Finds out which database a project has, from the files where frameworks and people write it.
 * Only the name of the driver is read, and never kept with anything else of the line.
 */
final class Dialect
{
    private const string POSTGRES = '(?:postgres(?:ql)?|postgre|pgsql|pdo_pgsql|pdo-pgsql)';
    private const string MYSQL = '(?:mysqli?|mysql2|mariadb|pdo_mysql|pdo-mysql)';
    /** Not modelled, and often only what a new project comes with: MySQL stands for it. */
    private const string OTHERS = '(?:sqlite3?|pdo_sqlite|sqlsrv|sqlserver|mssql|oci8|oracle)';

    /** Files, from what counts most, with the settings that name a driver there. */
    private const array ENVIRONMENTS = ['.env.local', '.env', '.env.dist', '.env.example'];
    private const array CONFIGURATIONS = [
        'config/database.php', 'config/packages/doctrine.yaml', 'config/packages/doctrine.yml', 'config/packages/doctrine.php', 'config/app_local.php', 'config/app.php',
        'app/Config/Database.php', 'config/db.php', 'config/common/params.php', 'config/params.php', 'config/autoload/global.php', 'config/autoload/local.php', 'config/autoload/database.global.php', 'common/config/main-local.php', 'app/settings.php', 'config/settings.php',
    ];

    /** @return array{string, ?string} mysql or postgres, and the file that says so */
    public static function find(string $root, ?string $scenario = null): array
    {
        $found = $scenario === null ? null : self::readDsn((string) @file_get_contents($scenario));
        if ($found !== null) {
            return [$found, basename((string) $scenario)];
        }
        foreach (self::ENVIRONMENTS as $file) {
            $text = is_file("{$root}/{$file}") ? (string) @file_get_contents("{$root}/{$file}") : '';
            // A line that is commented out counts for nothing.
            if (preg_match('/^\s*(?:export\s+)?(?:DATABASE_URL|DB_URL|DB_CONNECTION|DB_DRIVER|DB_DSN|database\.default\.DBDriver)\s*=\s*["\']?(' . self::POSTGRES . '|' . self::MYSQL . '|' . self::OTHERS . ')\b/im', $text, $match) === 1) {
                return self::name($match[1]) === null ? ['mysql', null] : [self::name($match[1]), $file];
            }
        }
        foreach (self::CONFIGURATIONS as $file) {
            $text = is_file("{$root}/{$file}") ? (string) preg_replace('~^\s*(?:#|//|\*|/\*).*$~m', '', (string) @file_get_contents("{$root}/{$file}")) : '';
            $patterns = [
                // 'default' => env('DB_CONNECTION', 'pgsql')
                '/[\'"]default[\'"]\s*=>\s*(?:env\(\s*[\'"]\w+[\'"]\s*,\s*)?[\'"](' . self::POSTGRES . '|' . self::MYSQL . '|' . self::OTHERS . ')[\'"]/i',
                '/\b(?:driver|DBDriver|url|dsn|adapter)[\'"]?\s*(?:=>|:|=)\s*[\'"]?(' . self::POSTGRES . '|' . self::MYSQL . ')\b/i',
                '/\bDriver\\\\(Postgres|Mysql)::class/',
                '/\bDriver\\\\(?:PDO\\\\)?(PgSQL|MySQL)\\\\/i',
            ];
            foreach ($text === '' ? [] : $patterns as $pattern) {
                if (preg_match($pattern, $text, $match) === 1) {
                    return self::name($match[1]) === null ? ['mysql', null] : [self::name($match[1]), $file];
                }
            }
            $found = self::readDsn($text);
            if ($found !== null) {
                return [$found, $file];
            }
        }
        return ['mysql', null];
    }

    /** new PDO('pgsql:host=...') */
    private static function readDsn(string $text): ?string
    {
        return preg_match('/[\'"](pgsql|mysql):(?:host|dbname|port|unix_socket)=/', $text, $match) === 1 ? self::name($match[1]) : null;
    }

    private static function name(string $driver): ?string
    {
        return match (1) {
            preg_match('/^' . self::POSTGRES . '$/i', $driver) => 'postgres',
            preg_match('/^' . self::MYSQL . '$/i', $driver) => 'mysql',
            default => null,
        };
    }
}
