<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use PhpParser\Node;
use PhpParser\NodeFinder;
use TlaPhp\Php\Attribute\Symmetric;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\Interpreter;

/**
 * The enums whose cases may change places. A state is the same as another when
 * some exchange of cases turns one into the other, so of all exchanges the text
 * that comes first stands for all of them.
 */
final class Symmetry
{
    /** Exchanges tried for each state. */
    private const int MOST = 720;

    /** @var list<Renaming> */
    private array $exchanges = [];
    /** Why some state was not taken for another. */
    private ?MadeOfCase $obstacle = null;

    /** @param array<string, ClassDef> $enums */
    private function __construct(public readonly array $enums)
    {
        $all = [new Renaming([], [])];
        $known = [];
        foreach ($enums as $enum) {
            $texts = self::readTexts($enum);
            $words = array_values(array_unique([...array_keys($texts), ...array_values(array_filter($texts, is_string(...)))]));
            if (array_intersect($words, $known) !== []) {
                throw new PhpSourceError('#[Symmetric] cannot tell apart the values of two enums that share a word', $enum->file, $enum->node->getStartLine());
            }
            array_push($known, ...$words);
            $next = [];
            foreach (self::permute(array_keys($texts)) as $order) {
                $names = $changed = [];
                foreach (array_keys($texts) as $index => $case) {
                    $names["{$enum->name}::{$case}"] = "{$enum->name}::{$order[$index]}";
                    $changed[$case] = $order[$index];
                    if ($texts[$case] !== null) {
                        $changed[$texts[$case]] = (string) $texts[$order[$index]];
                    }
                }
                foreach ($all as $before) {
                    $next[] = $before->join(new Renaming($names, $changed));
                }
            }
            $all = $next;
            if (count($all) > self::MOST) {
                throw new PhpSourceError('#[Symmetric] is for few cases: with these there are more than ' . self::MOST . ' ways to exchange them', $enum->file, $enum->node->getStartLine());
            }
        }
        $this->exchanges = $all;
    }

    /** @param iterable<ClassDef> $classes those that a check may meet */
    public static function find(iterable $classes, Interpreter $interpreter): ?self
    {
        $enums = [];
        foreach ($classes as $class) {
            foreach ($class->isEnum() ? $interpreter->natives->readAttributes($class->node->attrGroups, $class) : [] as [$name]) {
                if ($name === Symmetric::class) {
                    $enums[$class->name] = $class;
                }
            }
        }
        return $enums === [] ? null : new self($enums);
    }

    /** @return array<string, ?string> the value of each case, null without one */
    private static function readTexts(ClassDef $enum): array
    {
        $texts = [];
        foreach ($enum->node->stmts as $statement) {
            if ($statement instanceof Node\Stmt\EnumCase) {
                $value = $statement->expr;
                if ($value !== null && (!$value instanceof Node\Scalar\String_ || is_numeric($value->value))) {
                    throw new PhpSourceError('#[Symmetric] needs cases without values, or with words as values: numbers in a state do not tell which case they mean', $enum->file, $statement->getStartLine());
                }
                $texts[$statement->name->toString()] = $value?->value;
            }
        }
        // The text of one must never be the name of another.
        $same = array_filter($texts, static fn (?string $text, string $case) => $text === $case, ARRAY_FILTER_USE_BOTH);
        if ($same !== [] ? count($same) !== count($texts) : array_intersect(array_keys($texts), array_filter($texts, is_string(...))) !== []) {
            throw new PhpSourceError('#[Symmetric] needs values that are all equal to the names of their cases, or never', $enum->file, $enum->node->getStartLine());
        }
        return $texts;
    }

    /**
     * @param list<string> $items
     * @return iterable<list<string>>
     */
    private static function permute(array $items): iterable
    {
        if (count($items) < 2) {
            yield $items;
            return;
        }
        foreach ($items as $index => $item) {
            $rest = $items;
            unset($rest[$index]);
            foreach (self::permute(array_values($rest)) as $order) {
                yield [$item, ...$order];
            }
        }
    }

    /**
     * One text for all the states that an exchange of cases turns into this one. A
     * state with a text made of a case only stands for itself.
     *
     * @param \Closure(?Renaming): string $write a state, with these names instead of its own
     */
    public function choose(\Closure $write): string
    {
        $first = null;
        try {
            foreach ($this->exchanges as $names) {
                $text = $write($names);
                $first = $first === null || strcmp($text, $first) < 0 ? $text : $first;
            }
        } catch (MadeOfCase $obstacle) {
            $this->obstacle ??= $obstacle;
            return '!' . $write(null);
        }
        return (string) $first;
    }

    public function describeObstacle(): string
    {
        return $this->obstacle === null ? '' : ". Not those with a text that may be made of a case, such as {$this->obstacle->getMessage()}: they were all looked at";
    }

    /**
     * Where code of these files names a case or its value, which breaks the promise.
     *
     * @param array<string, array<Node>> $files statements by path, with resolved names
     */
    public function findNamed(array $files): ?string
    {
        foreach ($this->enums as $enum) {
            $texts = array_filter(self::readTexts($enum), is_string(...));
            $cases = array_keys(self::readTexts($enum));
            foreach ($files as $file => $statements) {
                $isOwn = static fn (Node $node) => $file === realpath($enum->file) && $node->getStartLine() >= $enum->node->getStartLine() && $node->getEndLine() <= $enum->node->getEndLine();
                $found = (new NodeFinder())->findFirst($statements, static fn (Node $node) => ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier
                        && (strcasecmp($node->class->toString(), $enum->name) === 0 || ($node->class->isSpecialClassName() && $isOwn($node)))
                        && in_array($node->name->toString(), $cases, true))
                    || ($node instanceof Node\Scalar\String_ && in_array($node->value, $texts, true) && !$isOwn($node)));
                if ($found !== null) {
                    $what = $found instanceof Node\Scalar\String_ ? "'{$found->value}'" : "{$enum->shortName}::" . ($found instanceof Node\Expr\ClassConstFetch && $found->name instanceof Node\Identifier ? $found->name->toString() : '');
                    return "WARNING: #[Symmetric] trusts that no code singles out a case of {$enum->shortName}, and " . basename($file) . ":{$found->getStartLine()} names {$what}. States where it matters may have been left out";
                }
            }
        }
        return null;
    }
}
