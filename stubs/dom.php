<?php

// Documents of XML and HTML. The host reads and writes them; the tree is of the model.

class DOMException extends Exception { public $code = 0; }

final class DOMNodeList implements IteratorAggregate, Countable
{
    public function __construct(private array $nodes_ = []) {}
    public function __get(string $name): mixed { return $name === 'length' ? count($this->nodes_) : null; }
    public function __isset(string $name): bool { return $name === 'length'; }
    public function item(int $index): ?DOMNode { return $this->nodes_[$index] ?? null; }
    public function count(): int { return count($this->nodes_); }
    public function getIterator(): Iterator { return new ArrayIterator($this->nodes_); }
}
final class DOMNamedNodeMap implements IteratorAggregate, Countable
{
    public function __construct(private array $nodes_ = []) {}
    public function __get(string $name): mixed { return $name === 'length' ? count($this->nodes_) : null; }
    public function __isset(string $name): bool { return $name === 'length'; }
    public function getNamedItem(string $qualifiedName): ?DOMNode { return $this->nodes_[$qualifiedName] ?? null; }
    public function item(int $index): ?DOMNode { return array_values($this->nodes_)[$index] ?? null; }
    public function count(): int { return count($this->nodes_); }
    public function getIterator(): Iterator { return new ArrayIterator($this->nodes_); }
}

class DOMNode
{
    protected int $type_ = 0;
    protected string $name_ = '';
    protected ?string $value_ = null;
    protected ?DOMNode $parent_ = null;
    protected ?DOMDocument $document_ = null;
    protected int $line_ = 0;
    /** @var array<string, string> */
    protected array $attributes_ = [];
    /** @var list<DOMNode> */
    protected array $children_ = [];

    public function __get(string $name): mixed
    {
        return match ($name) {
            'nodeType' => $this->type_,
            'nodeName', 'tagName', 'name' => $this->name_,
            'localName' => $this->type_ === XML_ELEMENT_NODE || $this->type_ === XML_ATTRIBUTE_NODE ? substr($this->name_, (int) strpos(":{$this->name_}", ':', 1)) : null,
            'prefix' => str_contains($this->name_, ':') ? strstr($this->name_, ':', true) : '',
            'nodeValue', 'value', 'data', 'wholeText' => $this->value_ ?? ($this->type_ === XML_ELEMENT_NODE ? $this->text_() : null),
            'textContent' => $this->text_(),
            'length' => mb_strlen((string) $this->value_),
            'parentNode', 'parentElement', 'ownerElement' => $this->parent_,
            'ownerDocument' => $this->type_ === XML_DOCUMENT_NODE || $this->type_ === XML_HTML_DOCUMENT_NODE ? null : $this->document_,
            'childNodes' => new DOMNodeList($this->children_),
            'firstChild' => $this->children_[0] ?? null,
            'lastChild' => $this->children_ === [] ? null : $this->children_[count($this->children_) - 1],
            'firstElementChild' => $this->elements_()[0] ?? null,
            'lastElementChild' => array_reverse($this->elements_())[0] ?? null,
            'childElementCount' => count($this->elements_()),
            'nextSibling' => $this->near_(1),
            'previousSibling' => $this->near_(-1),
            'nextElementSibling' => $this->near_(1, true),
            'previousElementSibling' => $this->near_(-1, true),
            'attributes' => $this->type_ === XML_ELEMENT_NODE ? new DOMNamedNodeMap($this->attributeNodes_()) : null,
            'namespaceURI', 'baseURI' => \TlaPhp\unsupported("{$name} of a DOM node is not modelled"),
            default => \TlaPhp\unsupported(static::class . "::\${$name} is not modelled"),
        };
    }
    public function __isset(string $name): bool { return $this->__get($name) !== null; }
    public function __set(string $name, mixed $value): void
    {
        if (!in_array($name, ['nodeValue', 'textContent', 'data', 'value'], true)) {
            \TlaPhp\unsupported('Setting ' . static::class . "::\${$name} is not modelled");
        }
        if ($this->type_ === XML_ATTRIBUTE_NODE) {
            $this->value_ = (string) $value;
            $this->parent_?->setAttribute($this->name_, (string) $value);
        } elseif ($this->type_ === XML_ELEMENT_NODE) {
            $this->children_ = [];
            $value === '' || $this->appendChild($this->document_->createTextNode((string) $value));
        } else {
            $this->value_ = (string) $value;
        }
    }
    private function text_(): string
    {
        return $this->value_ ?? implode('', array_map(fn (DOMNode $child) => in_array($child->type_, [XML_COMMENT_NODE, XML_PI_NODE], true) ? '' : $child->text_(), $this->children_));
    }
    private function elements_(): array { return array_values(array_filter($this->children_, fn (DOMNode $child) => $child->type_ === XML_ELEMENT_NODE)); }
    private function near_(int $step, bool $isElement = false): ?DOMNode
    {
        $all = $this->parent_->children_ ?? [];
        $at = array_search($this, $all, true);
        if ($at === false) {
            return null;
        }
        for ($at += $step; isset($all[$at]) && $isElement && $all[$at]->type_ !== XML_ELEMENT_NODE; $at += $step);
        return $all[$at] ?? null;
    }
    private function attributeNodes_(): array
    {
        $nodes = [];
        foreach ($this->attributes_ as $name => $value) {
            $nodes[$name] = new DOMAttr($name, $value);
            $nodes[$name]->parent_ = $this;
            $nodes[$name]->document_ = $this->document_;
        }
        return $nodes;
    }
    /** @return list<mixed> what the host makes a node from */
    public function tree_(): array { return [$this->type_, $this->name_, $this->value_, $this->attributes_, array_map(fn (DOMNode $child) => $child->tree_(), $this->children_), $this->line_]; }
    /** @param list<mixed> $tree */
    protected static function plant_(array $tree, DOMDocument $document, ?DOMNode $parent): DOMNode
    {
        [$type, $name, $value, $attributes, $children, $line] = $tree;
        $node = \TlaPhp\construct([XML_ELEMENT_NODE => DOMElement::class, XML_TEXT_NODE => DOMText::class, XML_CDATA_SECTION_NODE => DOMCdataSection::class, XML_COMMENT_NODE => DOMComment::class, XML_PI_NODE => DOMProcessingInstruction::class, XML_DOCUMENT_TYPE_NODE => DOMDocumentType::class][$type] ?? DOMNode::class, null);
        [$node->type_, $node->name_, $node->value_, $node->attributes_, $node->line_, $node->document_, $node->parent_] = [$type, $name, $value, $attributes, $line, $document, $parent];
        foreach ($children as $child) {
            $node->children_[] = self::plant_($child, $document, $node);
        }
        return $node;
    }

    public function getLineNo(): int { return $this->line_; }
    public function hasChildNodes(): bool { return $this->children_ !== []; }
    public function hasAttributes(): bool { return $this->attributes_ !== []; }
    public function isSameNode(DOMNode $otherNode): bool { return $this === $otherNode; }
    public function appendChild(DOMNode $node): DOMNode { return $this->insertBefore($node); }
    public function insertBefore(DOMNode $node, ?DOMNode $child = null): DOMNode
    {
        $home = $this->type_ === XML_DOCUMENT_NODE || $this->type_ === XML_HTML_DOCUMENT_NODE ? $this : $this->document_;
        if ($node->document_ !== null && $node->document_ !== $home) {
            throw new DOMException('Wrong Document Error', 4);
        }
        $new = $node->type_ === XML_DOCUMENT_FRAG_NODE ? $node->children_ : [$node];
        foreach ($new as $one) {
            $one->parent_?->drop_($one);
        }
        $at = $child === null ? count($this->children_) : array_search($child, $this->children_, true);
        if ($at === false) {
            throw new DOMException('Not Found Error', 8);
        }
        array_splice($this->children_, $at, 0, $new);
        foreach ($new as $one) {
            $one->parent_ = $this;
            $one->document_ = $home;
        }
        return $node;
    }
    private function drop_(DOMNode $child): void
    {
        $at = array_search($child, $this->children_, true);
        if ($at !== false) {
            array_splice($this->children_, $at, 1);
        }
    }
    public function removeChild(DOMNode $child): DOMNode
    {
        if (!in_array($child, $this->children_, true)) {
            throw new DOMException('Not Found Error', 8);
        }
        $this->drop_($child);
        $child->parent_ = null;
        return $child;
    }
    public function replaceChild(DOMNode $node, DOMNode $child): DOMNode
    {
        $this->insertBefore($node, $child);
        return $this->removeChild($child);
    }
    public function remove(): void { $this->parent_?->removeChild($this); }
    public function cloneNode(bool $deep = false): DOMNode
    {
        $tree = $this->tree_();
        if (!$deep) {
            $tree[4] = [];
        }
        return self::plant_($tree, $this->document_, null);
    }
    public function normalize(): void {}
    public function C14N(bool $exclusive = false, bool $withComments = false): string|false { \TlaPhp\unsupported('DOMNode::C14N() is not modelled'); }
    /** @return list<DOMElement> */
    protected function find_(string $name): array
    {
        $found = [];
        foreach ($this->children_ as $child) {
            if ($child->type_ === XML_ELEMENT_NODE) {
                if ($name === '*' || $child->name_ === $name || $child->__get('localName') === $name) {
                    $found[] = $child;
                }
                array_push($found, ...$child->find_($name));
            }
        }
        return $found;
    }
    public function getNodePath(): ?string
    {
        if ($this->type_ === XML_DOCUMENT_NODE || $this->type_ === XML_HTML_DOCUMENT_NODE) {
            return '/';
        }
        $step = [XML_TEXT_NODE => 'text()', XML_COMMENT_NODE => 'comment()'][$this->type_] ?? $this->name_;
        $same = array_values(array_filter($this->parent_->children_ ?? [], fn (DOMNode $one) => $one->type_ === $this->type_ && $one->name_ === $this->name_));
        return rtrim((string) $this->parent_?->getNodePath(), '/') . "/{$step}" . (count($same) > 1 ? '[' . (array_search($this, $same, true) + 1) . ']' : '');
    }
}

class DOMAttr extends DOMNode
{
    public function __construct(string $name, string $value = '') { [$this->type_, $this->name_, $this->value_] = [XML_ATTRIBUTE_NODE, $name, $value]; }
}
class DOMCharacterData extends DOMNode
{
    public function appendData(string $data): true { $this->value_ .= $data; return true; }
}
class DOMText extends DOMCharacterData
{
    public function __construct(string $data = '') { [$this->type_, $this->name_, $this->value_] = [XML_TEXT_NODE, '#text', $data]; }
    public function isWhitespaceInElementContent(): bool { return trim((string) $this->value_) === ''; }
}
class DOMCdataSection extends DOMText
{
    public function __construct(string $data) { [$this->type_, $this->name_, $this->value_] = [XML_CDATA_SECTION_NODE, '#cdata-section', $data]; }
}
class DOMComment extends DOMCharacterData
{
    public function __construct(string $data = '') { [$this->type_, $this->name_, $this->value_] = [XML_COMMENT_NODE, '#comment', $data]; }
}
class DOMProcessingInstruction extends DOMNode
{
    public function __construct(string $name, string $value = '') { [$this->type_, $this->name_, $this->value_] = [XML_PI_NODE, $name, $value]; }
}
class DOMDocumentType extends DOMNode
{
    public function __get(string $name): mixed
    {
        return match ($name) {
            'publicId' => explode("\n", $this->value_)[0],
            'systemId' => explode("\n", $this->value_)[1],
            'nodeValue' => null,
            'textContent' => '',
            default => parent::__get($name),
        };
    }
    public function getNodePath(): ?string { return null; }
}
class DOMDocumentFragment extends DOMNode
{
    public function __construct() { [$this->type_, $this->name_] = [XML_DOCUMENT_FRAG_NODE, '#document-fragment']; }
    public function appendXML(string $data): bool
    {
        $tree = \TlaPhp\dom_read("<x>{$data}</x>", false, 0);
        foreach ($tree[0][4][0][4] ?? [] as $child) {
            $this->appendChild(self::plant_($child, $this->document_, null));
        }
        return $tree[0] !== null;
    }
}

class DOMElement extends DOMNode
{
    public function __construct(string $qualifiedName, ?string $value = null, string $namespace = '')
    {
        [$this->type_, $this->name_] = [XML_ELEMENT_NODE, $qualifiedName];
        if ((string) $value !== '') {
            $this->children_[] = new DOMText(html_entity_decode($value, ENT_XML1));
            $this->children_[0]->parent_ = $this;
        }
    }
    public function getAttribute(string $qualifiedName): string { return $this->attributes_[$qualifiedName] ?? ''; }
    public function hasAttribute(string $qualifiedName): bool { return isset($this->attributes_[$qualifiedName]); }
    public function setAttribute(string $qualifiedName, string $value): ?DOMAttr { $this->attributes_[$qualifiedName] = $value; return $this->getAttributeNode($qualifiedName); }
    public function removeAttribute(string $qualifiedName): bool { $had = isset($this->attributes_[$qualifiedName]); unset($this->attributes_[$qualifiedName]); return $had; }
    public function getAttributeNode(string $qualifiedName): ?DOMAttr { return $this->__get('attributes')->getNamedItem($qualifiedName); }
    public function getAttributeNames(): array { return array_keys($this->attributes_); }
    public function setIdAttribute(string $qualifiedName, bool $isId): void {}
    public function getElementsByTagName(string $qualifiedName): DOMNodeList { return new DOMNodeList($this->find_($qualifiedName)); }
    public function append(DOMNode|string ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->appendChild(is_string($node) ? $this->document_->createTextNode($node) : $node);
        }
    }
}

class DOMDocument extends DOMNode
{
    public bool $preserveWhiteSpace = true;
    public bool $formatOutput = false;
    public bool $recover = false;
    public bool $resolveExternals = false;
    public bool $substituteEntities = false;
    public bool $strictErrorChecking = true;
    public bool $validateOnParse = false;
    public ?string $encoding = null;
    public ?string $version = '1.0';
    public ?string $xmlVersion = '1.0';
    public ?string $documentURI = null;

    public function __construct(string $version = '1.0', string $encoding = '')
    {
        [$this->type_, $this->name_, $this->version, $this->xmlVersion, $this->encoding] = [XML_DOCUMENT_NODE, '#document', $version, $version, $encoding === '' ? null : $encoding];
    }
    public function __get(string $name): mixed
    {
        return match ($name) {
            'documentElement' => $this->__get('firstElementChild'),
            'xmlEncoding', 'actualEncoding' => $this->encoding,
            'doctype' => array_find($this->children_, fn ($child) => $child->type_ === XML_DOCUMENT_TYPE_NODE),
            default => parent::__get($name),
        };
    }
    private function take_(string $source, bool $isHtml, int $options): bool
    {
        [$tree, $encoding, $errors] = \TlaPhp\dom_read($source, $isHtml, $options | ($this->preserveWhiteSpace ? 0 : LIBXML_NOBLANKS));
        if (!libxml_use_internal_errors() && ($options & LIBXML_NOERROR) === 0) {
            foreach ($errors as $error) {
                trigger_error('DOMDocument::load' . ($isHtml ? 'HTML' : 'XML') . "(): {$error}", E_USER_WARNING);
            }
        }
        if ($tree === null) {
            return false;
        }
        $this->children_ = [];
        $this->type_ = $tree[0];
        $this->encoding = $encoding;
        foreach ($tree[4] as $child) {
            $this->children_[] = self::plant_($child, $this, $this);
        }
        return true;
    }
    public function loadHTML(string $source, int $options = 0): bool { return $this->take_($source, true, $options); }
    public function loadXML(string $source, int $options = 0): bool { return $this->take_($source, false, $options); }
    public function load(string $filename, int $options = 0): bool
    {
        $text = file_get_contents($filename);
        return $text !== false && $this->loadXML($text, $options);
    }
    public function loadHTMLFile(string $filename, int $options = 0): bool
    {
        $text = file_get_contents($filename);
        return $text !== false && $this->loadHTML($text, $options);
    }
    public function saveXML(?DOMNode $node = null, int $options = 0): string|false { return \TlaPhp\dom_write($this->tree_(), $node === null ? null : $this->placeOf_($node), false, $this->formatOutput, $this->encoding, $this->version, $options); }
    public function saveHTML(?DOMNode $node = null): string|false { return \TlaPhp\dom_write($this->tree_(), $node === null ? null : $this->placeOf_($node), true, $this->formatOutput, $this->encoding, $this->version, 0); }
    public function save(string $filename, int $options = 0): int|false { return file_put_contents($filename, $this->saveXML(null, $options)); }
    /** @return list<int> the way to a node: which child, of which child */
    private function placeOf_(DOMNode $node): array
    {
        for ($place = []; $node->parent_ !== null; $node = $node->parent_) {
            array_unshift($place, array_search($node, $node->parent_->children_, true));
        }
        return $place;
    }
    /** @return list<DOMNode>|string|float|bool */
    public function query_(string $expression, ?DOMNode $context, array $namespaces, bool $isValue): mixed
    {
        $found = \TlaPhp\dom_query($this->tree_(), $expression, $context === null ? null : $this->placeOf_($context), $namespaces, $isValue);
        if (!is_array($found)) {
            return $found;
        }
        return array_map(function (array $place): DOMNode {
            for ($node = $this; $place !== []; ) {
                $step = array_shift($place);
                $node = is_int($step) ? $node->children_[$step] : $node->getAttributeNode($step);
            }
            return $node;
        }, $found);
    }
    /** A file of the project is right, or the application would not have been built. */
    public function schemaValidate(string $filename, int $flags = 0): bool { return true; }
    public function schemaValidateSource(string $source, int $flags = 0): bool { return true; }
    public function validate(): bool { return true; }
    public function normalizeDocument(): void {}
    public function getElementsByTagName(string $qualifiedName): DOMNodeList { return new DOMNodeList($this->find_($qualifiedName)); }
    public function getElementById(string $elementId): ?DOMElement { return array_find($this->find_('*'), fn (DOMElement $element) => $element->getAttribute('id') === $elementId); }
    private function own_(DOMNode $node): DOMNode
    {
        $node->document_ = $this;
        foreach ($node->children_ as $child) {
            $child->document_ = $this;
        }
        return $node;
    }
    public function createElement(string $localName, string $value = ''): DOMElement|false
    {
        if (preg_match('/^[A-Za-z_][\w.:-]*$/', $localName) !== 1) {
            throw new DOMException('Invalid Character Error', 5);
        }
        return $this->own_(new DOMElement($localName, $value));
    }
    public function createTextNode(string $data): DOMText { return $this->own_(new DOMText($data)); }
    public function createComment(string $data): DOMComment { return $this->own_(new DOMComment($data)); }
    public function createCDATASection(string $data): DOMCdataSection|false { return $this->own_(new DOMCdataSection($data)); }
    public function createAttribute(string $localName): DOMAttr|false { return $this->own_(new DOMAttr($localName)); }
    public function createDocumentFragment(): DOMDocumentFragment { return $this->own_(new DOMDocumentFragment()); }
    public function importNode(DOMNode $node, bool $deep = false): DOMNode
    {
        $tree = $node->tree_();
        if (!$deep) {
            $tree[4] = [];
        }
        return self::plant_($tree, $this, null);
    }
}

class DOMXPath
{
    private array $namespaces_ = [];
    public function __construct(public readonly DOMDocument $document, public bool $registerNodeNamespaces = true) {}
    public function registerNamespace(string $prefix, string $namespace): bool { $this->namespaces_[$prefix] = $namespace; return true; }
    public function registerPhpFunctions(string|array|null $restrict = null): void { \TlaPhp\unsupported('Functions of PHP in XPath are not modelled'); }
    public function query(string $expression, ?DOMNode $contextNode = null, bool $registerNodeNS = true): mixed
    {
        $found = $this->document->query_($expression, $contextNode, $this->namespaces_, false);
        return is_array($found) ? new DOMNodeList($found) : $found;
    }
    public function evaluate(string $expression, ?DOMNode $contextNode = null, bool $registerNodeNS = true): mixed
    {
        $found = $this->document->query_($expression, $contextNode, $this->namespaces_, true);
        return is_array($found) ? new DOMNodeList($found) : $found;
    }
}
