<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What the classes of the intl extension answer: see stubs/intl.php. Their answers depend on nothing but what they are given. */
final class Intl
{
    private const array CLASSES = ['Locale', 'NumberFormatter', 'IntlDateFormatter', 'MessageFormatter', 'Collator', 'Transliterator'];

    /**
     * @param array<mixed> $arguments
     * @param array<mixed>|null $made the arguments of the constructor, for a method of an object
     * @param list<array{string, array<mixed>}> $set the methods that were called on it since
     * @return array{mixed, int, string} the answer, with those of its arguments that are references, and the error
     */
    public static function call(Interpreter $interpreter, string $what, array $arguments, ?array $made, array $set): array
    {
        if (!extension_loaded('intl')) {
            throw $interpreter->unsupported("{$what}() needs the intl extension in the PHP that runs this command");
        }
        [$class, $method] = explode('::', $what) + [1 => ''];
        if ($what === 'error_name') {
            return [intl_error_name(...$arguments), 0, ''];
        }
        if (!in_array($class, self::CLASSES, true)) {
            throw new \LogicException("No class {$class} of intl");
        }
        try {
            if ($what === 'Transliterator::id') {
                return [self::transliterator($arguments)?->id, 0, ''];
            }
            if ($made === null) {
                return [@$class::$method(...$arguments), 0, ''];
            }
            $object = $class === 'Transliterator' ? self::transliterator($made) : new $class(...$made);
            foreach ($set as [$name, $given]) {
                $object->$name(...$given);
            }
            $answer = match ($method) {
                'parse' => $class === 'MessageFormatter' ? $object->parse(...$arguments) : self::parse($object, $arguments),
                'parseCurrency', 'localtime', 'sort', 'asort', 'sortWithSortKeys' => self::change($object, $method, $arguments),
                default => @$object->$method(...$arguments),
            };
            return [$answer, (int) $object->getErrorCode(), (string) $object->getErrorMessage()];
        } catch (\IntlException $error) {
            throw $interpreter->error('IntlException', $error->getMessage(), $error->getCode());
        }
    }

    /** @param array<mixed> $made */
    private static function transliterator(array $made): ?\Transliterator
    {
        return $made[0] !== null ? @\Transliterator::create($made[0], $made[2]) : @\Transliterator::createFromRules($made[1], $made[2]);
    }

    /**
     * @param array<mixed> $arguments the last one is where to begin
     * @return array{mixed, ?int}
     */
    private static function parse(\NumberFormatter|\IntlDateFormatter $object, array $arguments): array
    {
        $offset = array_pop($arguments);
        if ($offset === null) {
            return [@$object->parse(...$arguments), null];
        }
        return [$object instanceof \NumberFormatter ? @$object->parse($arguments[0], $arguments[1], $offset) : @$object->parse($arguments[0], $offset), $offset];
    }

    /**
     * @param array<mixed> $arguments
     * @return array<mixed>
     */
    private static function change(object $object, string $method, array $arguments): array
    {
        if ($method === 'parseCurrency') {
            [$text, $currency, $offset] = $arguments;
            $answer = $offset === null ? @$object->parseCurrency($text, $currency) : @$object->parseCurrency($text, $currency, $offset);
            return [$answer, $currency, $offset];
        }
        if ($method === 'localtime') {
            [$text, $offset] = $arguments;
            $answer = $offset === null ? @$object->localtime($text) : @$object->localtime($text, $offset);
            return [$answer, $offset];
        }
        [$array] = $arguments;
        $answer = $method === 'sortWithSortKeys' ? $object->sortWithSortKeys($array) : $object->$method($array, $arguments[1]);
        return [$answer, $array];
    }
}
