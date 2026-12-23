<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use TlaPhp\Php\PhpSourceError;

/**
 * What is known of the attributes on the application's classes. An attribute can
 * change what the framework does with a class, so one that no adapter knows is an
 * error, and one of a package without an adapter is a note. Only what a scenario uses is
 * looked at: a class when there is an object of it, and a method when it runs.
 */
final class AttributeRules
{
    private const string UNREAD = ' is not read: whatever its package does with it is not in the model.';
    /** Of a service, see `missing` of Obj. */
    public const string MISSING = ' could not be built. Nothing used it: that would be an error.';
    /** Read by the adapters, or without an effect on what is modelled. */
    private const string KNOWN = '~^(
        Doctrine\\\\ORM\\\\Mapping\\\\.*
        | Doctrine\\\\Bundle\\\\DoctrineBundle\\\\Attribute\\\\As\w+Listener
        | Gedmo\\\\Mapping\\\\Annotation\\\\(Timestampable|Blameable|SoftDeleteable)
        | Symfony\\\\Bridge\\\\Doctrine\\\\Validator\\\\Constraints\\\\.*
        | Symfony\\\\Component\\\\(Messenger\\\\Attribute\\\\(AsMessage|AsMessageHandler)|EventDispatcher\\\\Attribute\\\\AsEventListener)
        | Symfony\\\\Component\\\\(Routing\\\\(Attribute|Annotation)|Validator\\\\Constraints|Serializer\\\\(Attribute|Annotation)|Console\\\\Attribute|OptionsResolver\\\\.*)\\\\.*
        | Symfony\\\\Contracts\\\\Service\\\\Attribute\\\\Required
        | Symfony\\\\Component\\\\DependencyInjection\\\\Attribute\\\\(AsDecorator|AutowireDecorated|Autowire|AsAlias|Autoconfigure|AutoconfigureTag|Exclude|AsTaggedItem|Target)
        | Symfony\\\\Component\\\\HttpKernel\\\\Attribute\\\\AsController
        | Symfony\\\\(Component\\\\TypeInfo|UX)\\\\.*
        | Illuminate\\\\Database\\\\Eloquent\\\\Attributes\\\\(ObservedBy|ScopedBy|UseFactory|UsePolicy|Scope)
        | Illuminate\\\\Container\\\\Attributes\\\\Config
        | Illuminate\\\\Queue\\\\Attributes\\\\WithoutRelations
        | DI\\\\Attribute\\\\Inject
    )$~xi';

    /** What a framework does before it calls a controller, which a scenario calls itself. */
    private const string CONTROLLER = '~^(
        Symfony\\\\Component\\\\(HttpKernel|Security\\\\Http|Security\\\\Csrf|ExpressionLanguage)\\\\Attribute\\\\.*
        | Symfony\\\\Bridge\\\\(Twig|Doctrine)\\\\Attribute\\\\.*
        | Illuminate\\\\Routing\\\\Attributes\\\\.*
        | CodeIgniter\\\\Router\\\\Attributes\\\\.*
        | Yiisoft\\\\(Input\\\\Http|Validator|Hydrator|RequestModel)\\\\.*
    )$~xi';

    /** @return list<string> what the user must know about the attributes of a class, but not of its methods */
    public static function check(Program $program, ClassDef $class): array
    {
        $groups = $class->node->attrGroups;
        foreach ($class->node->stmts as $statement) {
            if ($statement instanceof Stmt\Property || $statement instanceof Stmt\ClassConst || $statement instanceof Stmt\EnumCase) {
                array_push($groups, ...$statement->attrGroups);
            }
        }
        return self::read($program, $groups, $class->name, $class->file);
    }

    /** @return list<string> */
    public static function checkMethod(Program $program, Stmt\ClassMethod $method, string $class, string $file): array
    {
        $groups = $method->attrGroups;
        foreach ($method->params as $param) {
            array_push($groups, ...$param->attrGroups);
        }
        return self::read($program, $groups, $class, $file);
    }

    /**
     * @param array<Node\AttributeGroup> $groups
     * @return list<string>
     */
    private static function read(Program $program, array $groups, string $class, string $file): array
    {
        if ($program->isWhole) {
            // The framework reads them, as it does in production.
            return [];
        }
        $notes = [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = $attribute->name->toString();
                if (str_starts_with($name, 'TlaPhp\\') && !class_exists($name)) {
                    $known = 'TlaPhp\\Php\\Attribute' . substr($name, (int) strrpos($name, '\\'));
                    throw new PhpSourceError("There is no attribute {$name}" . (class_exists($known) ? ": it is {$known}" : ''), $file, $attribute->getStartLine());
                }
                if (!str_contains($name, '\\') || str_starts_with($name, 'TlaPhp\\') || preg_match(self::KNOWN, $name) === 1) {
                    continue;
                }
                $short = substr($name, strrpos($name, '\\') + 1);
                if (preg_match(self::CONTROLLER, $name) === 1) {
                    $notes[] = "#[{$short}] is not applied: a scenario calls the method itself, with the arguments it gives.";
                } elseif ($program->isFrameworkName($name)) {
                    throw new PhpSourceError("The attribute #[{$name}] of {$class} is not modelled, and it may change what the framework does", $file, $attribute->getStartLine());
                } elseif (!$program->isOwn($name)) {
                    $notes[] = "#[{$name}]" . self::UNREAD;
                }
            }
        }
        return $notes;
    }

    /**
     * An attribute of ours written without its `use`, or with another namespace: PHP says nothing about it, and the
     * check it asks for would be left out.
     *
     * @param Node $node a class, a method or a function, and all inside it
     * @param string $owner the full name of the class or function, which says the namespace it is in
     * @param \Closure(string): bool $isDeclared whether the project has a class of that name, which is then meant
     */
    public static function needImport(Node $node, string $owner, string $file, \Closure $isDeclared): void
    {
        $namespace = substr($owner, 0, (int) strrpos($owner, '\\'));
        foreach ((new NodeFinder())->findInstanceOf([$node], Node\Attribute::class) as $attribute) {
            $name = $attribute->name->toString();
            $at = strrpos($name, '\\');
            $known = 'TlaPhp\\Php\\Attribute\\' . ($at === false ? $name : substr($name, $at + 1));
            if (str_starts_with($name, 'TlaPhp\\') && !class_exists($name) && !class_exists($known)) {
                throw new PhpSourceError("There is no attribute {$name}", $file, $attribute->getStartLine());
            }
            $isNear = substr($name, 0, (int) $at) === $namespace || str_starts_with($name, 'TlaPhp\\');
            if ($isNear && $name !== $known && class_exists($known) && !$isDeclared($name)) {
                throw new PhpSourceError("There is no attribute {$name}: write `use {$known};`", $file, $attribute->getStartLine());
            }
        }
    }

    public static function needOwn(ClassDef $class, Program $program): void
    {
        self::needImport($class->node, $class->name, $class->file, static fn (string $name) => $program->find($name) !== null);
    }

    /**
     * With one note for all the attributes that are not read, and one for all the services that could not be built.
     *
     * @param list<string> $notes
     * @return list<string>
     */
    public static function join(array $notes): array
    {
        foreach ([self::UNREAD => ' are not read: whatever their packages do with them is not in the model.', self::MISSING => ' could not be built. Nothing used them: that would be an error.'] as $one => $many) {
            $found = array_values(array_filter($notes, static fn (string $note) => str_ends_with($note, $one)));
            if (count($found) > 1) {
                $names = array_map(static fn (string $note) => substr($note, 0, -strlen($one)), $found);
                sort($names);
                $notes = [...array_values(array_diff($notes, $found)), implode(', ', $names) . $many];
            }
        }
        return $notes;
    }
}
