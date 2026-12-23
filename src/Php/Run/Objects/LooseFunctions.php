<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\Objects;

use PhpParser\Node\Stmt;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\FunctionDef;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\Scope;

/**
 * The functions of a file, checked as if they were the methods of one object whose
 * properties are the global variables.
 */
final class LooseFunctions
{
    private const array CHECKS = ['Invariant', 'Constraint', 'Always', 'Eventually', 'Refines', 'View', 'Fair'];

    /** A class that stands for the functions of a file, or null when it has none, or when its classes are what to check. */
    public static function find(Program $program, string $file): ?ClassDef
    {
        $functions = [];
        foreach ($program->getFunctionsOf($file) as $function) {
            $position = strrpos($function->name, '\\');
            $functions[strtolower($position === false ? $function->name : substr($function->name, $position + 1))] = $function;
        }
        if ($functions === []) {
            return null;
        }
        $isMarked = array_filter($functions, static fn (FunctionDef $function) => self::hasCheck($function->node instanceof Stmt\Function_ ? $function->node->attrGroups : [])) !== [];
        foreach ($isMarked ? [] : $program->getClassNames($file) as $name) {
            $class = $program->findIn($file, $name);
            if (!$class->isAbstract() && !$class->isEnum() && !$class->isA('Throwable')) {
                return null;
            }
        }
        return $program->addFunctions($functions, $file);
    }

    /** @param array<\PhpParser\Node\AttributeGroup> $groups */
    private static function hasCheck(array $groups): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = $attribute->name->toString();
                if (str_starts_with($name, 'TlaPhp\\Php\\Attribute\\') && in_array(substr($name, 21), self::CHECKS, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Does something while the properties of an object are the global variables.
     *
     * @template T
     * @param \Closure(Scope): T $do
     * @return T
     */
    public static function with(Obj $object, FunctionDef $function, Interpreter $interpreter, \Closure $do): mixed
    {
        $scope = new Scope($function, null);
        $scope->vars = &$object->props;
        $interpreter->globals = $scope;
        try {
            return $do($scope);
        } finally {
            $interpreter->globals = null;
            // The properties must not stay a reference, which a copy would share.
            $props = $object->props;
            unset($scope->vars, $object->props);
            $object->props = $props;
        }
    }
}
