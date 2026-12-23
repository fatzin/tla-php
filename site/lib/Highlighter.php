<?php

declare(strict_types=1);

namespace TlaPhp\Site;

/** Marks the parts of a piece of code. PHP reads itself; the others need a few rules. */
final class Highlighter
{
    public static function highlight(string $code, string $language): string
    {
        return match ($language) {
            'php' => self::php($code),
            'bash' => self::rules($code, ['c' => '(?<=^|\s)#[^\n]*', 's' => '\'[^\'\n]*\'|"[^"\n]*"', 'k' => '^[\w.\/-]+', 'v' => '(?<=\s)--?[\w-]+']),
            'yaml' => self::rules($code, ['c' => '(?<=^|\s)#[^\n]*', 's' => '\'[^\'\n]*\'|"[^"\n]*"', 'k' => '[\w-]+(?=:(\s|$))']),
            'tla' => self::rules($code, ['c' => '\\\\\*[^\n]*|\(\*.*?\*\)', 's' => '"[^"\n]*"', 'k' => '\b(?:MODULE|EXTENDS|CONSTANTS?|VARIABLES?|ASSUME|THEOREM|INSTANCE|LOCAL|LET|IN|IF|THEN|ELSE|CASE|OTHER|CHOOSE|UNCHANGED|DOMAIN|SUBSET|UNION|ENABLED|EXCEPT|WITH)\b|\b[WS]F_\w+|\[\]|<>', 'n' => '\b\d+\b']),
            default => self::output($code),
        };
    }

    private static function php(string $code): string
    {
        $hasTag = str_starts_with(ltrim($code), '<?php');
        $tokens = \PhpToken::tokenize($hasTag ? $code : "<?php\n{$code}");
        if (!$hasTag) {
            array_shift($tokens);
        }
        $html = '';
        $depth = 0; // of an attribute
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1]->text ?? '';
            if ($token->is(T_ATTRIBUTE)) {
                $depth = 1;
            } elseif ($depth > 0) {
                $depth += $token->text === '[' ? 1 : ($token->text === ']' ? -1 : 0);
            }
            $class = match (true) {
                $token->is([T_COMMENT, T_DOC_COMMENT]) => 'c',
                $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) || $token->text === '"' => 's',
                $token->is([T_LNUMBER, T_DNUMBER]) => 'n',
                $token->is(T_VARIABLE) => 'v',
                $token->is(T_ATTRIBUTE), $depth > 0 && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]), $token->text === ']' && $depth === 0 && self::closesAttribute($tokens, $index) => 'a',
                $token->is(T_STRING) && in_array(strtolower($token->text), ['true', 'false', 'null', 'int', 'string', 'bool', 'void', 'float', 'mixed', 'self', 'iterable'], true) => 'k',
                $token->is(T_STRING) && $next === '(' => 'f',
                $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && preg_match('/(^|\\\\)[A-Z]\w*$/', $token->text) === 1 => 't',
                $token->id >= 256 && preg_match('/^[a-z_?]+(php)?$/i', trim($token->text)) === 1 && !$token->is([T_STRING, T_WHITESPACE, T_INLINE_HTML]) => 'k',
                default => null,
            };
            $html .= self::mark($token->text, $class);
        }
        return $html;
    }

    /** @param array<\PhpToken> $tokens */
    private static function closesAttribute(array $tokens, int $at): bool
    {
        for ($depth = 0; $at >= 0; $at--) {
            $text = $tokens[$at]->text;
            $depth += $text === ']' ? 1 : ($text === '[' || $text === '#[' ? -1 : 0);
            if ($depth === 0) {
                return $text === '#[';
            }
        }
        return false;
    }

    /** @param array<string, string> $rules class => pattern, the first that fits wins */
    private static function rules(string $code, array $rules): string
    {
        $pattern = '~' . implode('|', array_map(static fn (string $class, string $rule) => "(?<{$class}>{$rule})", array_keys($rules), $rules)) . '~ms';
        $html = '';
        $end = 0;
        preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            [$text, $at] = $match[0];
            $class = array_key_first(array_filter(array_intersect_key($match, $rules), static fn (array $group) => $group[0] !== null));
            $html .= self::escape(substr($code, $end, $at - $end)) . self::mark($text, $class);
            $end = $at + strlen($text);
        }
        return $html . self::escape(substr($code, $end));
    }

    /** What a command prints. The steps of a process have the color of that process, as on the front page. */
    private static function output(string $code): string
    {
        $process = null;
        $html = [];
        foreach (explode("\n", $code) as $line) {
            $text = self::escape($line);
            if (preg_match('/^\s*\d+\. .*?#(\d+):/', $line, $match) === 1) {
                $process = (((int) $match[1] - 1) % 3) + 1;
                $text = (string) preg_replace('/^(\s*\d+\.) (.*?#\d+:)/', "$1 <span class=\"p{$process}\">$2</span>", $text);
            } elseif (preg_match('/^\s+at \S+:\d+/', $line) === 1) {
                $text = self::mark($line, 'c');
            } elseif (preg_match('/^\$ /', $line) === 1) {
                $text = '<span class="prompt">$</span> ' . self::mark(substr($line, 2), 'command');
            } elseif (preg_match('/^(Invariant|Property|Action property|Temporal|Deadlock|Not as one after the other|Error)\b.*(violated|reached|other|:)/', $line) === 1) {
                $text = self::mark($line, 'bad');
            } elseif (str_starts_with($line, 'No error found')) {
                $text = self::mark($line, 'good');
            }
            $html[] = $text;
        }
        return implode("\n", $html);
    }

    private static function mark(string $text, ?string $class): string
    {
        return $class === null || trim($text) === '' ? self::escape($text) : "<span class=\"{$class}\">" . self::escape($text) . '</span>';
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE);
    }
}
