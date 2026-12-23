<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use TlaPhp\Php\PhpSourceError;

/** Reads the YAML that framework configuration uses: nested maps and lists, plain and quoted scalars. */
final class Yaml
{
    /** @var list<array{int, string, int}> indentation, text and line number */
    private array $lines = [];
    private int $at = 0;

    private function __construct(private readonly string $file)
    {
        foreach (explode("\n", (string) file_get_contents($file)) as $index => $line) {
            $text = rtrim((string) preg_replace('/^((?:[^\'"#]|\'[^\']*\'|"(?:[^"\\\\]|\\\\.)*"|(?<=\S)[#\'"])*?)(?:(?<=\s)|^)#.*$/', '$1', $line));
            if (trim($text) !== '' && trim($text) !== '---') {
                $this->lines[] = [strlen($text) - strlen(ltrim($text)), ltrim($text), $index + 1];
            }
        }
    }

    public static function parse(string $file): mixed
    {
        $yaml = new self($file);
        return $yaml->lines === [] ? [] : $yaml->block($yaml->lines[0][0]);
    }

    private function fail(string $reason): PhpSourceError
    {
        return new PhpSourceError($reason, $this->file, $this->lines[$this->at][2] ?? 0);
    }

    /** @return array<int|string, mixed> the lines with this indentation */
    private function block(int $indent): array
    {
        $result = [];
        while (isset($this->lines[$this->at]) && $this->lines[$this->at][0] >= $indent) {
            [$own, $text] = $this->lines[$this->at];
            if ($own !== $indent) {
                throw $this->fail('This indentation is not understood');
            }
            if ($text === '-' || str_starts_with($text, '- ')) {
                $rest = ltrim(substr($text, 1));
                if ($rest !== '' && preg_match('/^(\'[^\']*\'|"[^"]*"|[^\s\'"\[{][^:]*):(\s|$)/', $rest) !== 1) {
                    $this->at++;
                    $result[] = $this->scalar($rest);
                    continue;
                }
                // A map or list that starts on the line of its dash.
                if ($rest === '') {
                    $this->at++;
                    $result[] = $this->nested($indent);
                } else {
                    $inner = $indent + strlen($text) - strlen($rest);
                    $this->lines[$this->at] = [$inner, $rest, $this->lines[$this->at][2]];
                    $result[] = $this->block($inner);
                }
                continue;
            }
            if (preg_match('/^(\'[^\']*\'|"[^"]*"|[^\s\'"\[{][^:]*(?:::?[^\s:]+)*):(?:\s+(.*))?$/', $text, $match) !== 1) {
                throw $this->fail("This YAML is not understood: {$text}");
            }
            $this->at++;
            $key = trim($match[1], '\'"');
            $result[$key] = ($match[2] ?? '') === '' ? $this->nested($indent) : $this->scalar($match[2]);
        }
        return $result;
    }

    private function nested(int $indent): mixed
    {
        $next = $this->lines[$this->at] ?? null;
        if ($next === null || $next[0] < $indent || ($next[0] === $indent && !str_starts_with($next[1], '-'))) {
            return null;
        }
        return $this->block($next[0]);
    }

    private function scalar(string $text): mixed
    {
        $text = trim($text);
        if ($text[0] === '[' || $text[0] === '{') {
            $at = 0;
            $value = $this->flow($text, $at);
            if (trim(substr($text, $at)) !== '') {
                throw $this->fail("This YAML is not understood: {$text}");
            }
            return $value;
        }
        if (in_array($text[0], ['|', '>', '&', '*'], true)) {
            throw $this->fail("This YAML is not understood: {$text}");
        }
        if ($text[0] === "'") {
            return str_replace("''", "'", substr($text, 1, -1));
        }
        if ($text[0] === '"') {
            return strtr(substr($text, 1, -1), ['\\\\' => '\\', '\\"' => '"', '\n' => "\n", '\t' => "\t"]);
        }
        return match (strtolower($text)) {
            'true', 'yes', 'on' => true,
            'false', 'no', 'off' => false,
            'null', '~' => null,
            default => preg_match('/^-?\d+$/', $text) === 1 ? (int) $text : (is_numeric($text) ? (float) $text : $text),
        };
    }

    /** A list or map in one line, from $at on. */
    private function flow(string $text, int &$at): mixed
    {
        $isMap = $text[$at++] === '{';
        $result = [];
        while (true) {
            $at += strspn($text, " \t,", $at);
            $next = $text[$at] ?? throw $this->fail("This YAML is not understood: {$text}");
            if ($next === ($isMap ? '}' : ']')) {
                $at++;
                return $result;
            }
            $key = null;
            if ($isMap) {
                if (preg_match('/\G(\'[^\']*\'|"[^"]*"|[^\s,:{}\[\]]+)\s*(?::\s*|(?=[,}]))/', $text, $match, 0, $at) !== 1) {
                    throw $this->fail("This YAML is not understood: {$text}");
                }
                $key = trim($match[1], '\'"');
                $at += strlen($match[0]);
            }
            $next = $text[$at] ?? '';
            if ($next === '[' || $next === '{') {
                $value = $this->flow($text, $at);
            } elseif (preg_match('/\G(?:\'(?:[^\']|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|[^,\[\]{}]+)/', $text, $match, 0, $at) === 1) {
                $value = $this->scalar($match[0]);
                $at += strlen($match[0]);
            } else {
                $value = null;
            }
            if ($key === null) {
                $result[] = $value;
            } else {
                $result[$key] = $value;
            }
        }
    }
}
