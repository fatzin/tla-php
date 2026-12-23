<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/** What a request has to bring, as far as the code that answers it shows: the fields of its body, and who has to be logged in. */
final class RequestReader
{
    /** Methods that take a field by its name. */
    private const string READS = '/^(input|get|post|getpost|getvar|getjsonvar|getdata|string|integer|float|boolean|date|enum|json|getbodyparam|getparam|getpostparam|fromPost|filled|has)$/i';
    private const string REQUEST = '/request|payload|\bparams\b|\binput\b/i';
    private const string DATA = '/^(data|body|input|payload|params|post|json|values|fields|form|_POST)$/';

    /** The code of the method and of all that it calls. */
    public readonly string $text;
    /** @var list<Stmt\ClassMethod> */
    private array $methods = [];

    public function __construct(private readonly Sources $sources, EffectReader $reader, private readonly ?string $class, private readonly ?string $method)
    {
        $text = '';
        if ($class !== null && $method !== null) {
            $reader->read($class, $method);
            foreach (["{$class}::{$method}", ...$reader->getCalls($class, $method)] as $called) {
                [$node] = $this->sources->findMethod(...explode('::', $called)) ?? [null];
                if ($node !== null) {
                    $this->methods[] = $node;
                    $text .= (new Standard())->prettyPrint([$node]) . "\n";
                }
            }
            // A controller of a framework that checks its input elsewhere calls that by $this.
            foreach ($this->methods === [] ? [] : (new NodeFinder())->findInstanceOf($this->methods[0]->stmts ?? [], Expr\MethodCall::class) as $call) {
                if ($call->var instanceof Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier) {
                    $own = $this->sources->findMethod($class, $call->name->toString())[0] ?? null;
                    if ($own !== null && !in_array($own, $this->methods, true)) {
                        $this->methods[] = $own;
                        $text .= (new Standard())->prettyPrint([$own]) . "\n";
                    }
                }
            }
        }
        foreach ($this->methods === [] ? [] : $this->methods[0]->params as $param) {
            $type = Sources::nameOf($param->type);
            $authorize = $type !== null && $this->sources->isA($type, '~\\\\FormRequest$~') ? $this->sources->findMethod($type, 'authorize')[0] ?? null : null;
            $text .= $authorize === null ? '' : (new Standard())->prettyPrint([$authorize]) . "\n";
        }
        $this->text = $text;
    }

    /**
     * @param array<string, mixed> $about what the framework says of the route
     * @return array<string, string> the fields, each with the rules or the type that the code has for it
     */
    public function getFields(array $about): array
    {
        $fields = [];
        foreach ($this->methods[0]->params ?? [] as $param) {
            $type = Sources::nameOf($param->type);
            if ($type !== null && $this->sources->isA($type, '~\\\\FormRequest$~')) {
                $rules = $this->sources->findMethod($type, 'rules')[0] ?? null;
                foreach ($rules === null ? [] : (new NodeFinder())->findInstanceOf($rules->stmts ?? [], Stmt\Return_::class) as $return) {
                    $fields += $return->expr instanceof Expr\Array_ ? self::readRules($return->expr) : [];
                }
            } elseif ($type !== null && Sources::hasAttribute($param, '~\\\\MapRequestPayload$~')) {
                $fields += $this->readData($type);
            }
        }
        if (is_string($about['input'] ?? null) || is_string($about['resource'] ?? null)) {
            $fields += $this->readData($about['input'] ?? $about['resource']);
        }
        if ($fields !== []) {
            return $fields;
        }
        $finder = new NodeFinder();
        // `$data['fails'] ?? false` is something that most requests do not bring.
        $optional = [];
        foreach ($this->methods as $method) {
            foreach ($finder->findInstanceOf($method->stmts ?? [], Expr\BinaryOp\Coalesce::class) as $node) {
                if ($node->right instanceof Expr\ConstFetch && in_array($node->right->name->toLowerString(), ['true', 'false'], true)) {
                    $optional[] = $node->left;
                }
            }
        }
        foreach ($this->methods as $method) {
            foreach ($finder->find($method->stmts ?? [], static fn (Node $node) => !in_array($node, $optional, true) && ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\ArrayDimFetch)) as $node) {
                if ($node instanceof Expr\ArrayDimFetch) {
                    if ($node->dim instanceof Node\Scalar\String_ && $node->var instanceof Expr\Variable && is_string($node->var->name) && preg_match(self::DATA, $node->var->name) === 1) {
                        $fields[$node->dim->value] ??= '';
                    }
                    continue;
                }
                $name = $node->name instanceof Node\Identifier ? $node->name->toString() : '';
                $args = $node->isFirstClassCallable() ? [] : $node->getArgs();
                foreach (preg_match('/^(validate|validateWithBag|make|createInputFilter|setRules)$/', $name) === 1 ? $args : [] as $arg) {
                    $fields = ($arg->value instanceof Expr\Array_ ? self::readRules($arg->value) : []) + $fields;
                }
                if ($node instanceof Expr\MethodCall && preg_match(self::READS, $name) === 1 && preg_match(self::REQUEST, (new Standard())->prettyPrintExpr($node->var)) === 1 && preg_match('/query|cookies|headers|session|attributes/i', (new Standard())->prettyPrintExpr($node->var)) !== 1) {
                    $first = $args[0]->value ?? null;
                    foreach ($first instanceof Expr\Array_ ? $first->items : [] as $item) {
                        if ($item->value instanceof Node\Scalar\String_) {
                            $fields[$item->value->value] ??= '';
                        }
                    }
                    if ($first instanceof Node\Scalar\String_) {
                        $fields[$first->value] ??= strtolower($name);
                    }
                }
            }
        }
        return array_filter($fields, static fn (string $name) => preg_match('/^\w+(\.[a-z_]\w*)*$/i', $name) === 1, ARRAY_FILTER_USE_KEY);
    }

    /** A text that the code compares a field with, such as that of the first arm of a `match`: with any other it does nothing. */
    public function getExpected(string $field): ?string
    {
        $isField = static function (?Node $node) use ($field): bool {
            while ($node instanceof Expr\Cast || $node instanceof Expr\BinaryOp\Coalesce) {
                $node = $node instanceof Expr\Cast ? $node->expr : $node->left;
            }
            $key = $node instanceof Expr\ArrayDimFetch ? $node->dim : ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && preg_match(self::READS, $node->name->toString()) === 1 ? $node->args[0]->value ?? null : null);
            return $key instanceof Node\Scalar\String_ && $key->value === $field;
        };
        foreach ($this->methods as $method) {
            foreach ((new NodeFinder())->find($method->stmts ?? [], static fn (Node $node) => $node instanceof Expr\Match_ || $node instanceof Stmt\Switch_ || $node instanceof Expr\BinaryOp) as $node) {
                $texts = match (true) {
                    $node instanceof Expr\Match_ => $isField($node->cond) ? array_merge(...array_map(static fn (Node\MatchArm $arm) => $arm->conds ?? [], $node->arms)) : [],
                    $node instanceof Stmt\Switch_ => $isField($node->cond) ? array_column($node->cases, 'cond') : [],
                    preg_match('/^[!=]==?$/', $node->getOperatorSigil()) !== 1 => [],
                    default => [$isField($node->left) ? $node->right : null, $isField($node->right) ? $node->left : null],
                };
                foreach ($texts as $text) {
                    if ($text instanceof Node\Scalar\String_ && $text->value !== '') {
                        return $text->value;
                    }
                }
            }
        }
        return null;
    }

    /** @return array{string, string|null}|null the header that holds a signature of the body, and the code that makes it, when a scenario can run that */
    public function getSignature(): ?array
    {
        if (preg_match('/hash_hmac|hash_equals|openssl_verify|constructEvent/i', $this->text) !== 1
            || preg_match('/(?:header|headers->get|getHeaderLine|getHeader)\(\s*[\'"]([\w-]*(?:signature|hmac|digest)[\w-]*)[\'"]/i', $this->text, $header) !== 1) {
            return null;
        }
        $isKnown = preg_match('/hash_hmac\((\'\w+\'), [^,]*(?:getContent|getBody)\([^,]*, (config\(\'[\w.-]+\'\)|\$_ENV\[\'\w+\'\])\)/', $this->text, $match) === 1;
        return [$header[1], $isKnown ? "hash_hmac({$match[1]}, json_encode(\$body), {$match[2]})" : null];
    }

    /** Whether the code takes the body as a whole, and gives it to a record. */
    public function takesAll(): bool
    {
        return preg_match('/getData\(\)|getParsedBody\(\)|getBodyParams\(\)|->post\(\)|getPost\(\)|->all\(\)|getJSON\(|toArray\(\)|\$_POST\b|\bcreate\(\$data\)/', $this->text) === 1;
    }

    /** @return array<string, string> */
    private static function readRules(Expr\Array_ $rules): array
    {
        $fields = [];
        foreach ($rules->items as $item) {
            if ($item?->key instanceof Node\Scalar\String_ && preg_match('/^\w+$/', $item->key->value) === 1) {
                $fields[$item->key->value] = (new Standard())->prettyPrintExpr($item->value);
            }
        }
        // `['title' => 'A product']` is no list of rules.
        return $fields;
    }

    /** @return array<string, string> what a class that holds the data of a request has */
    private function readData(string $class): array
    {
        $node = $this->sources->find($class)['node'] ?? null;
        $fields = [];
        foreach ($node instanceof Stmt\Class_ ? $node->getProperties() : [] as $property) {
            $name = $property->props[0]->name->toString();
            $isSet = $property->isPublic() || $node->getMethod('set' . ucfirst($name)) !== null;
            if (!$isSet || $property->isStatic() || $property->isReadonly() || Sources::hasAttribute($property, '~\\\\(Id|GeneratedValue|OneToMany|ManyToMany|ManyToOne|OneToOne)$~')) {
                continue;
            }
            $fields[$name] = self::printType($property->type) . ' ' . (new Standard())->prettyPrint($property->attrGroups === [] ? [] : [new Stmt\Property(0, $property->props, [], null, $property->attrGroups)]);
        }
        foreach ($node instanceof Stmt\Class_ ? $node->getMethod('__construct')?->params ?? [] : [] as $param) {
            if ($param->flags !== 0 && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $fields[$param->var->name] = self::printType($param->type);
            }
        }
        return $fields;
    }

    private static function printType(?Node $type): string
    {
        return $type === null ? '' : (new Standard())->prettyPrint([$type instanceof Node\Name || $type instanceof Node\Identifier || $type instanceof Node\ComplexType ? new Stmt\Property(1, [new Node\PropertyItem('x')], [], $type) : new Stmt\Nop()]);
    }

    /** The name that the session has the user by, in code without a framework. */
    public function getSessionKey(): ?string
    {
        foreach (['/\$_SESSION\[[\'"](\w*(?:user|account|customer|member|usuario|cliente)\w*)[\'"]\]/i', '/session\(\)->get\([\'"](\w*(?:user|account|customer|member|usuario|cliente)\w*)[\'"]/i'] as $pattern) {
            if (preg_match($pattern, $this->text, $match) === 1) {
                return $match[1];
            }
        }
        return null;
    }
}
