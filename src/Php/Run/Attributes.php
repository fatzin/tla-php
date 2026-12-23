<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/** Makes the objects of attributes, with what PHP checks before it does. */
final class Attributes
{
    private const array TARGETS = [1 => 'class', 2 => 'function', 4 => 'method', 8 => 'property', 16 => 'class constant', 32 => 'parameter', 64 => 'constant'];

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /**
     * @param int $target one of Attribute::TARGET_...
     * @param list<Node\Attribute> $all those of the same thing
     * @param ClassDef|null $class whose code they are in
     * @param string $file where they are written
     */
    public function create(Node\Attribute $attribute, int $target, array $all, ?ClassDef $class, string $file, bool $isStrict, bool $isOfHook = false): Obj
    {
        $name = $attribute->name->toString();
        $of = $this->interpreter->findClass($name) ?? throw $this->interpreter->error('Error', "Attribute class \"{$name}\" not found");
        $flags = $this->readFlags($of);
        if ($flags !== null) {
            if (($flags & $target) === 0) {
                $allowed = implode(', ', array_filter(self::TARGETS, static fn (int $bit) => ($flags & $bit) !== 0, ARRAY_FILTER_USE_KEY));
                throw $this->interpreter->error('Error', "Attribute \"{$of->name}\" cannot target " . self::TARGETS[$target] . " (allowed targets: {$allowed})");
            }
            $isRepeated = count(array_filter($all, static fn (Node\Attribute $other) => strcasecmp($other->name->toString(), $name) === 0)) > 1;
            if ($isRepeated && ($flags & 128) === 0) {
                throw $this->interpreter->error('Error', "Attribute \"{$of->name}\" must not be repeated");
            }
        }
        $problem = $class === null ? null : $this->findProblem(strtolower($of->name), $target, $all, $class, $isOfHook);
        if ($problem !== null) {
            throw $this->interpreter->error('Error', $problem);
        }
        return $this->interpreter->makeAttribute($attribute, $class, $file, $isStrict);
    }

    /** @return int|null what it may be put on and whether more than once, or null for a stand-in that does not say */
    private function readFlags(ClassDef $of): ?int
    {
        if (Reflector::isInternal($of) && class_exists($of->name, false)) {
            $marker = (new \ReflectionClass($of->name))->getAttributes(\Attribute::class)[0] ?? throw $this->refuse($of);
            return $marker->getArguments()[0] ?? 127;
        }
        $marker = null;
        foreach ($of->node->attrGroups as $group) {
            foreach ($group->attrs as $one) {
                $marker ??= $one->name->toLowerString() === 'attribute' ? $one : null;
            }
        }
        if ($marker === null) {
            return $of->isStub ? null : throw $this->refuse($of);
        }
        if ($marker->args === []) {
            return 127;
        }
        $flags = $this->interpreter->evaluateConstant($marker->args[0]->value, $of);
        if (!is_int($flags)) {
            throw $this->interpreter->error('Error', 'Attribute::__construct(): Argument #1 ($flags) must be of type int, ' . Types::nameOf($flags) . ' given');
        }
        return ($flags & ~255) === 0 ? $flags : throw $this->interpreter->error('Error', 'Invalid attribute flags specified');
    }

    private function refuse(ClassDef $of): Thrown
    {
        return $this->interpreter->error('Error', "Attempting to use non-attribute class \"{$of->name}\" as attribute");
    }

    /**
     * What PHP has against an attribute of its own, when #[\DelayedTargetValidation] left it for later.
     *
     * @param list<Node\Attribute> $all
     */
    private function findProblem(string $name, int $target, array $all, ClassDef $class, bool $isOfHook): ?string
    {
        if (array_filter($all, static fn (Node\Attribute $other) => $other->name->toLowerString() === 'delayedtargetvalidation') === []) {
            return null;
        }
        if ($name === 'nodiscard') {
            return $isOfHook ? '#[\NoDiscard] is not supported for property hooks' : null;
        }
        if ($target !== 1) {
            return null;
        }
        $node = $class->node;
        $kind = match (true) {
            $node instanceof Stmt\Trait_ => 'trait',
            $node instanceof Stmt\Interface_ => 'interface',
            $node instanceof Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $isWrong = match ($name) {
            'allowdynamicproperties' => $kind !== 'class' || ($node instanceof Stmt\Class_ && $node->isReadonly()),
            'attribute' => $kind !== 'class' || ($node instanceof Stmt\Class_ && $node->isAbstract()),
            'deprecated' => $kind !== 'trait',
            default => false,
        };
        if ($kind === 'class' && $name !== 'deprecated') {
            $kind = $name === 'attribute' ? 'abstract class' : 'readonly class';
        }
        $written = ['allowdynamicproperties' => 'AllowDynamicProperties', 'attribute' => 'Attribute', 'deprecated' => 'Deprecated'][$name] ?? '';
        return $isWrong ? "Cannot apply #[\\{$written}] to {$kind} {$class->name}" : null;
    }
}
