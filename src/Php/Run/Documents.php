<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** Lets the host read, write and search a document of XML or HTML. A node is a list: type, name, value, attributes, children, line. */
final class Documents
{
    /** @return array{?list<mixed>, ?string, list<string>, list<array<string, int|string>>} the document, its encoding and what is wrong with it, as warnings and as libxml says it */
    public static function read(string $source, bool $isHtml, int $options): array
    {
        $kept = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        // Nothing is read from the network or from other files.
        $isRead = $source !== '' && ($isHtml ? $document->loadHTML($source, $options | LIBXML_NONET) : $document->loadXML($source, ($options | LIBXML_NONET) & ~(LIBXML_NOENT | LIBXML_DTDLOAD | LIBXML_XINCLUDE)));
        $raw = libxml_get_errors();
        $errors = array_map(static fn (\LibXMLError $error) => trim($error->message) . " in Entity, line: {$error->line}", $raw);
        libxml_clear_errors();
        libxml_use_internal_errors($kept);
        return [$isRead ? self::take($document) : null, $document->encoding, $errors, array_map(get_object_vars(...), $raw)];
    }

    /** @return list<mixed> */
    private static function take(\DOMNode $node): array
    {
        $attributes = $children = [];
        if ($node instanceof \DOMElement) {
            $namespaces = (new \DOMXPath($node->ownerDocument))->query('namespace::*[not(. = ../../namespace::*)]', $node);
            foreach ($namespaces === false ? [] : $namespaces as $namespace) {
                $namespace->nodeValue === 'http://www.w3.org/XML/1998/namespace' || $attributes[$namespace->nodeName] = (string) $namespace->nodeValue;
            }
            foreach ($node->attributes as $attribute) {
                $attributes[$attribute->nodeName] = (string) $attribute->nodeValue;
            }
        }
        foreach ($node->childNodes as $child) {
            $children[] = self::take($child);
        }
        $hasText = $node instanceof \DOMCharacterData || $node instanceof \DOMProcessingInstruction;
        return [$node->nodeType, $node->nodeName, $hasText ? $node->nodeValue : ($node instanceof \DOMDocumentType ? "{$node->publicId}\n{$node->systemId}" : null), $attributes, $children, $node->getLineNo()];
    }

    /**
     * @param list<mixed> $tree of a document
     * @return array{\DOMDocument, \SplObjectStorage<\DOMNode, list<int>>} the document, and the way to each node
     */
    private static function make(array $tree): array
    {
        $document = new \DOMDocument();
        foreach ($tree[4] as $child) {
            if ($child[0] === XML_DOCUMENT_TYPE_NODE) {
                [$public, $system] = explode("\n", (string) $child[2]);
                $document = (new \DOMImplementation())->createDocument(null, '', (new \DOMImplementation())->createDocumentType($child[1], $public, $system));
            }
        }
        $places = new \SplObjectStorage();
        $places[$document] = [];
        $add = static function (\DOMNode $parent, array $children, array $place, array $spaces) use (&$add, $document, $places): void {
            foreach ($children as $index => [$type, $name, $value, $attributes, $below]) {
                if ($type === XML_DOCUMENT_TYPE_NODE) {
                    $places[$document->doctype] = [...$place, $index];
                    continue;
                }
                $known = $spaces;
                foreach ($attributes as $attribute => $uri) {
                    if ($attribute === 'xmlns' || str_starts_with((string) $attribute, 'xmlns:')) {
                        $known[substr((string) $attribute, 6)] = $uri;
                    }
                }
                $space = static fn (string $name, bool $isElement): ?string => str_contains($name, ':') ? $known[strstr($name, ':', true)] ?? null : ($isElement ? $known[''] ?? null : null);
                $node = match ($type) {
                    XML_ELEMENT_NODE => $space($name, true) === null ? $document->createElement($name) : $document->createElementNS($space($name, true), $name),
                    XML_CDATA_SECTION_NODE => $document->createCDATASection((string) $value),
                    XML_COMMENT_NODE => $document->createComment((string) $value),
                    XML_PI_NODE => $document->createProcessingInstruction($name, (string) $value),
                    XML_ENTITY_REF_NODE => $document->createEntityReference($name),
                    default => $document->createTextNode((string) $value),
                };
                $parent->appendChild($node);
                foreach ($attributes as $attribute => $text) {
                    $attribute = (string) $attribute;
                    $uri = str_starts_with($attribute, 'xmlns') ? 'http://www.w3.org/2000/xmlns/' : $space($attribute, false);
                    $uri === null ? $node->setAttribute($attribute, $text) : $node->setAttributeNS($uri, $attribute, $text);
                }
                $places[$node] = [...$place, $index];
                $add($node, $below, [...$place, $index], $known);
            }
        };
        $add($document, $tree[4], [], ['xml' => 'http://www.w3.org/XML/1998/namespace']);
        return [$document, $places];
    }

    /**
     * @param \SplObjectStorage<\DOMNode, list<int>> $places
     * @param list<int> $wanted
     */
    private static function at(\SplObjectStorage $places, array $wanted): ?\DOMNode
    {
        foreach ($places as $node) {
            if ($places[$node] === $wanted) {
                return $node;
            }
        }
        return null;
    }

    /**
     * @param list<mixed> $tree
     * @param list<int>|null $place of the node to write, or null for the document
     */
    public static function write(array $tree, ?array $place, bool $isHtml, bool $isFormatted, ?string $encoding, ?string $version, int $options): string|false
    {
        [$document, $places] = self::make($tree);
        $document->formatOutput = $isFormatted;
        if ($encoding !== null) {
            $document->encoding = $encoding;
        }
        $document->xmlVersion = $version ?? '1.0';
        $node = $place === null ? null : self::at($places, $place);
        return $isHtml ? $document->saveHTML($node) : $document->saveXML($node, $options);
    }

    /**
     * @param list<mixed> $tree
     * @param list<int>|null $place where the search starts
     * @param array<string, string> $namespaces
     * @return list<list<int|string>>|string|float|bool the ways to the nodes; that of an attribute ends with its name
     */
    public static function query(array $tree, string $expression, ?array $place, array $namespaces, bool $isValue): array|string|float|bool
    {
        [$document, $places] = self::make($tree);
        $xpath = new \DOMXPath($document);
        foreach ($namespaces as $prefix => $uri) {
            $xpath->registerNamespace($prefix, $uri);
        }
        $context = $place === null ? null : self::at($places, $place);
        $found = @($isValue ? $xpath->evaluate($expression, $context) : $xpath->query($expression, $context));
        if (!$found instanceof \DOMNodeList) {
            return $found;
        }
        $ways = [];
        foreach ($found as $node) {
            $ways[] = $node instanceof \DOMAttr ? [...$places[$node->ownerElement], $node->nodeName] : $places[$node];
        }
        return $ways;
    }
}
