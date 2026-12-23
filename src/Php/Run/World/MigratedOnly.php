<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\Run\Glob;

/**
 * What only the migrations of Doctrine say. The tables of such an application come from its mapping, which has no triggers
 * and may lack a unique index that somebody wrote by hand: a scenario without it finds races that the database refuses.
 */
final class MigratedOnly
{
    /**
     * @param list<string> $known the indexes of the mapping, in lower case
     * @return list<string> notes
     */
    public static function find(string $root, array $known): array
    {
        /** @var array<string, array{string, string, string}> $made what it is, its table and its file, by kind and name */
        $made = [];
        $files = Glob::any("{$root}/migrations/*.php", "{$root}/migrations/*/*.php", "{$root}/migrations/*/*/*.php", "{$root}/src/Migrations/*.php", "{$root}/src/Migrations/*/*.php");
        usort($files, static fn (string $one, string $other) => strcmp(basename($one), basename($other)));
        $name = '[`"\\\\]*(?:\w+[`"\\\\]*\.[`"\\\\]*)?(?<%s>\w+)[`"\\\\]*';
        [$what, $table] = [sprintf($name, 'name'), sprintf($name, 'table')];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            // down() takes back what up() does.
            $up = preg_match('/function\s+up\s*\(.*?(?=function\s+(?:down|postUp|preDown)\s*\(|\z)/is', $text, $match) === 1 ? $match[0] : '';
            $patterns = [
                'unique' => "/\\bCREATE\\s+UNIQUE\\s+INDEX\\s+(?:CONCURRENTLY\\s+)?(?:IF\\s+NOT\\s+EXISTS\\s+)?{$what}\\s+ON\\s+(?:ONLY\\s+)?{$table}/i",
                'added' => "/\\bALTER\\s+TABLE\\s+(?:ONLY\\s+)?{$table}[^;]*?\\bADD\\s+(?:CONSTRAINT\\s+)?(?:UNIQUE\\s+(?:INDEX|KEY)\\s+)?{$what}\\s*(?:UNIQUE\\s*)?\\(/i",
                'trigger' => "/\\bCREATE\\s+(?:OR\\s+REPLACE\\s+)?(?:CONSTRAINT\\s+)?TRIGGER\\s+{$what}\\s.*?\\bON\\s+{$table}/is",
                'dropped' => "/\\bDROP\\s+(?<kind>INDEX|CONSTRAINT|TRIGGER|TABLE)\\s+(?:CONCURRENTLY\\s+)?(?:IF\\s+EXISTS\\s+)?{$what}/i",
            ];
            $steps = [];
            foreach ($patterns as $kind => $pattern) {
                preg_match_all($pattern, $up, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    if ($kind !== 'added' || preg_match('/\bUNIQUE\b/i', $match[0][0]) === 1) {
                        $steps[$match[0][1]] = [$kind, strtolower($match['name'][0]), strtolower($match['table'][0] ?? ''), strtolower($match['kind'][0] ?? '')];
                    }
                }
            }
            ksort($steps);
            foreach ($steps as [$kind, $called, $of, $dropped]) {
                if ($kind === 'dropped') {
                    $made = array_filter($made, static fn (array $one, string $key) => $dropped === 'table' ? $one[1] !== $called : $key !== ($dropped === 'trigger' ? 'trigger ' : 'unique index ') . $called, ARRAY_FILTER_USE_BOTH);
                } else {
                    $type = $kind === 'trigger' ? 'trigger' : 'unique index';
                    $made["{$type} {$called}"] = [$type, $of, basename($file)];
                }
            }
        }
        $notes = [];
        foreach ($made as $key => [$type, $of, $file]) {
            $called = substr($key, strlen($type) + 1);
            if ($type === 'trigger') {
                $notes[] = "The TRIGGER {$called} of the database is not modelled ({$file})";
            } elseif (!in_array($called, $known, true)) {
                $notes[] = "WARNING: the unique index {$called} of {$of} is only in the migration {$file}, and the tables come from the mapping of Doctrine, so rows that it refuses are accepted. Add it to the mapping, or give the tables with Model::schema()";
            }
        }
        return $notes;
    }
}
