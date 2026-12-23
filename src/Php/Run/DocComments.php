<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Which comment is the documentation of something. PHP takes the last one that it read by then, wherever it stands,
 * unless a `}` came after it or something else took it.
 */
final class DocComments
{
    private const string BLANK = '~\G(?:\s+|/\*.*?\*/|(?://|\#(?!\[))[^\n]*+)++~s';

    /** @var array<string, list<\PhpToken>> what ends the search in each file, and the comments */
    private array $tokens = [];

    public function __construct(private readonly Program $program)
    {
    }

    /**
     * @param Node $node a class, a function, a hook, a parameter, or one property, constant or case of a statement
     * @param Node|null $statement the statement that a property or constant is in
     */
    public function find(string $file, Node $node, ?Node $statement = null): ?string
    {
        $text = $this->program->getText($file);
        if ($text === null || $node->getStartFilePos() < 0) {
            return $node->getDocComment()?->getText();
        }
        [$start, $end] = $this->findEnds($text, $node, $statement);
        $groups = $statement instanceof Stmt\Property || $statement instanceof Stmt\ClassConst ? $statement->attrGroups : ($node->attrGroups ?? []);
        $isMember = $statement !== null || $node instanceof Stmt\ClassMethod || $node instanceof Stmt\EnumCase || $node instanceof Node\Param || $node instanceof Node\PropertyHook;
        $tokens = $this->tokens[$file] ??= array_values(array_filter(\PhpToken::tokenize($text), static fn (\PhpToken $token) => $token->is([T_DOC_COMMENT, T_FUNCTION, T_FN, T_CASE, T_CONST, T_VARIABLE, T_ATTRIBUTE, T_NAMESPACE, '}'])));
        for ($low = 0, $high = count($tokens); $low < $high;) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $tokens[$middle]->pos < $end ? [$middle + 1, $high] : [$low, $middle];
        }
        $isPast = !$node instanceof Stmt\EnumCase; // it takes the comment at the word `case`
        while (--$low >= 0) {
            $token = $tokens[$low];
            if (!$isPast) {
                $isPast = $token->is(T_CASE);
                continue;
            }
            foreach ($groups as $group) {
                if ($token->pos >= $group->getStartFilePos() && $token->pos <= $group->getEndFilePos()) {
                    continue 2;
                }
            }
            if ($token->is(T_DOC_COMMENT)) {
                // One that is behind another member is of that one, but for a case, which has its own by then.
                for ($before = $low; $before > 0 && $tokens[$before]->is(T_DOC_COMMENT); $before--);
                $isOther = $isMember && $token->pos < $start && !$tokens[$before]->is(T_CASE) && preg_match('~\G(?:\s+|/\*.*?\*/)*+[,;=)]~s', $text, offset: $token->pos + strlen($token->text)) === 1;
                return $isOther ? null : $token->text;
            }
            if ($token->is(['}', T_NAMESPACE]) || ($token->pos < $start && ($isMember || !$token->is([T_VARIABLE, T_CONST])))) {
                return null;
            }
        }
        return null;
    }

    /** @return array{int, int} where it begins, and where PHP takes the comment */
    private function findEnds(string $text, Node $node, ?Node $statement): array
    {
        $start = $node->getStartFilePos();
        $last = $start;
        foreach ($node->attrGroups ?? [] as $group) {
            $last = $group->getEndFilePos() + 1;
        }
        if ($node instanceof Stmt\ClassLike) {
            foreach ([$node->name, $node->extends ?? null, ...($node->implements ?? [])] as $part) {
                foreach (is_array($part) ? $part : [$part] as $one) {
                    $last = max($last, $one?->getEndFilePos() ?? 0);
                }
            }
            return [$start, self::findNext($text, '{', $last)];
        }
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) {
            return [$start, $node->name->getEndFilePos() + 1];
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            return [$start, self::findNext($text, '(', $last)];
        }
        if ($node instanceof Stmt\EnumCase) {
            return [$start, $node->name->getStartFilePos() - 1];
        }
        $end = $node instanceof Node\Param ? $node->var->getEndFilePos() + 1 : ($node instanceof Node\PropertyHook ? $node->name->getEndFilePos() + 1 : $node->getEndFilePos() + 1);
        $isFirst = $statement !== null && ($statement->props ?? $statement->consts ?? [])[0] === $node;
        // It reads the next word before it takes the comment.
        return [$isFirst ? $statement->getStartFilePos() : $start, preg_match(self::BLANK, $text, $match, 0, $end) === 1 ? $end + strlen($match[0]) : $end];
    }

    private static function findNext(string $text, string $what, int $from): int
    {
        $at = strpos($text, $what, $from);
        return $at === false ? strlen($text) : $at;
    }
}
