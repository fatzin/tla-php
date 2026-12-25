<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use TlaPhp\Php\Run\World\NotModelled;

/**
 * What SimpleXML says of a document. The program has the text and the way to an element, which are plain values that
 * a state can hold; here PHP's own SimpleXML goes that way again, so each answer is the one of PHP.
 */
final class XmlDocuments
{
    private const int MOST = 5000;
    /** With these a document may name files of this computer. */
    private const int READS_FILES = LIBXML_NOENT | LIBXML_DTDLOAD | LIBXML_DTDATTR | LIBXML_DTDVALID | LIBXML_XINCLUDE;

    /** @var array<string, \SimpleXMLElement> what was reached, by document and way; none of them is ever changed */
    private array $known = [];

    /** @var array<string, array{list<array<string, int|string>>, list<string>}> what libxml says of a document: as a list, and as the warnings of PHP */
    private array $errors = [];

    /**
     * @param array{string, int, string, bool} $document
     * @return array{list<array<string, int|string>>, list<string>}
     */
    public function errorsOf(array $document): array
    {
        $this->reach($document, []);
        return $this->errors[md5(serialize($document))] ?? [[], []];
    }

    /** @param array{string, int, string, bool} $document the text, the options, and the namespace that was asked for */
    public function isWellFormed(array $document): bool
    {
        return $this->reach($document, []) !== null;
    }

    /**
     * @param array{string, int, string, bool} $document
     * @param list<list<mixed>> $steps
     * @param list<mixed> $args
     */
    public function ask(array $document, array $steps, string $question, array $args): mixed
    {
        $element = $this->reach($document, $steps);
        if ($element === null) {
            return null;
        }
        return match ($question) {
            'exists' => true,
            'text' => (string) $element,
            'int' => (int) $element,
            'float' => (float) $element,
            'number' => $element + 0,
            'bool' => (bool) $element,
            'name' => $element->getName(),
            'count' => count($element),
            'keys' => $this->listKeys($document, $steps, $element),
            'has' => isset($element->{$args[0]}),
            'empty' => empty($element->{$args[0]}),
            'has_item' => isset($element[$args[0]]),
            'empty_item' => empty($element[$args[0]]),
            'members' => $this->listMembers((array) $element),
            'xml' => $element->asXML(),
            'namespaces' => $element->getNamespaces(...$args),
            'document_namespaces' => $element->getDocNamespaces(...$args),
            'xpath' => is_array($found = $element->xpath($args[0])) ? count($found) : $found,
            default => throw new \LogicException("Nothing answers {$question}"),
        };
    }

    /** @return list<int|string> the names that foreach gives */
    private function listKeys(array $document, array $steps, \SimpleXMLElement $element): array
    {
        $keys = [];
        foreach ($element as $key => $child) {
            $this->remember($this->nameOf($document, [...$steps, ['nth', count($keys)]]), $child);
            $keys[] = $key;
        }
        return $keys;
    }

    /**
     * What (array) gives, with the way to each element in place of it.
     *
     * @param array<int|string, mixed> $members
     * @return array<int|string, array{string, mixed}>
     */
    private function listMembers(array $members): array
    {
        $shown = [];
        foreach ($members as $name => $value) {
            $toStep = static fn (int $nth) => $name === 'comment' ? throw new NotModelled('The comments of a document of XML are not modelled in an array') : [['property', (string) $name], ['nth', $nth]];
            $shown[$name] = match (true) {
                $value instanceof \SimpleXMLElement => ['element', $toStep(0)],
                $name !== '@attributes' && is_array($value) => ['list', array_map(static fn (mixed $one, int $nth) => $one instanceof \SimpleXMLElement ? ['element', $toStep($nth)] : ['value', $one], $value, array_keys($value))],
                default => ['value', $value],
            };
        }
        return $shown;
    }

    private function nameOf(array $document, array $steps): string
    {
        return hash('xxh128', serialize($document)) . serialize($steps);
    }

    private function remember(string $name, \SimpleXMLElement $element): \SimpleXMLElement
    {
        if (count($this->known) >= self::MOST) {
            $this->known = [];
        }
        return $this->known[$name] = $element;
    }

    private function reach(array $document, array $steps): ?\SimpleXMLElement
    {
        $name = $this->nameOf($document, $steps);
        if (isset($this->known[$name])) {
            return $this->known[$name];
        }
        $element = $steps === [] ? $this->read(...$document) : $this->follow($this->reach($document, array_slice($steps, 0, -1)), $steps[count($steps) - 1]);
        return $element === null ? null : $this->remember($name, $element);
    }

    private function read(string $text, int $options, string $namespace, bool $isPrefix): ?\SimpleXMLElement
    {
        if (!function_exists('simplexml_load_string')) {
            throw new NotModelled('This PHP has no SimpleXML, which the application uses');
        }
        if (($options & self::READS_FILES) !== 0 && stripos($text, '<!DOCTYPE') !== false) {
            throw new NotModelled('An option of libxml that reads other files is not modelled for a document with a DOCTYPE');
        }
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $read = static fn () => simplexml_load_string($text, \SimpleXMLElement::class, ($options & ~self::READS_FILES) | LIBXML_NONET, $namespace, $isPrefix);
        $root = $read();
        $errors = array_map(get_object_vars(...), libxml_get_errors());
        libxml_clear_errors();
        if ($errors !== []) {
            $warnings = [];
            libxml_use_internal_errors(false);
            set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = (string) preg_replace('/^simplexml_load_string\(\): /', '', $message);
                return true;
            });
            try {
                $read();
            } finally {
                restore_error_handler();
            }
            $this->errors[md5(serialize([$text, $options, $namespace, $isPrefix]))] = [$errors, $warnings];
        }
        libxml_use_internal_errors($before);
        return $root === false ? null : $root;
    }

    /** @param list<mixed> $step */
    private function follow(?\SimpleXMLElement $element, array $step): ?\SimpleXMLElement
    {
        if ($element === null) {
            return null;
        }
        $found = match ($step[0]) {
            'property' => $element->{$step[1]},
            'item' => $element[$step[1]],
            'children' => $element->children($step[1], $step[2]),
            'attributes' => $element->attributes($step[1], $step[2]),
            'nth' => $this->findNth($element, $step[1]),
            'xpath' => ($element->xpath($step[1]) ?: [])[$step[2]] ?? null,
            'prefix' => $this->nameNamespace($element, $step[1], $step[2]),
            default => throw new \LogicException("No step is called {$step[0]}"),
        };
        return $found instanceof \SimpleXMLElement ? $found : null;
    }

    private function findNth(\SimpleXMLElement $element, int $nth): ?\SimpleXMLElement
    {
        foreach ($element as $child) {
            if ($nth-- === 0) {
                return $child;
            }
        }
        return null;
    }

    /** The same element with one more prefix for xpath(), as an object of its own. */
    private function nameNamespace(\SimpleXMLElement $element, string $prefix, string $namespace): ?\SimpleXMLElement
    {
        $same = ($element->xpath('.') ?: [])[0] ?? null;
        $same?->registerXPathNamespace($prefix, $namespace);
        return $same;
    }
}
