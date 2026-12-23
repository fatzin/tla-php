<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Value\Value;

/** A call in a trace, with what it returned or threw. */
final readonly class Call
{
    /**
     * @param list<Value> $arguments
     * @param array{class: string, file: string, line: int}|null $thrown
     */
    public function __construct(
        public MethodInfo $method,
        public array $arguments,
        /** Null when it threw, and when the result could not be worked out. */
        public ?Value $returned = null,
        public ?array $thrown = null,
        /** The line of the `return` that ran. */
        public ?int $returnLine = null,
    ) {
    }

    public function toCode(): string
    {
        $arguments = [];
        foreach ($this->method->getParameters() as $index => $parameter) {
            if (isset($this->arguments[$index])) {
                $arguments[] = "{$parameter->name}: " . PhpValue::toCode($this->arguments[$index], $parameter->type);
            }
        }
        $isConstructor = strtolower($this->method->name) === '__construct';
        return ($isConstructor ? "new {$this->method->class->shortName}" : $this->method->name) . '(' . implode(', ', $arguments) . ')';
    }

    /** What came back, or '' for nothing. */
    public function getResult(): string
    {
        if ($this->thrown !== null) {
            return "threw {$this->thrown['class']} at line {$this->thrown['line']}";
        }
        $type = $this->method->getReturnType();
        return $this->returned === null || $type === null || $type->kind === Kind::Null
            ? ''
            : 'returned ' . PhpValue::toCode($this->returned, $type) . ($this->returnLine === null ? '' : " at line {$this->returnLine}");
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $arguments = [];
        foreach ($this->method->getParameters() as $index => $parameter) {
            if (isset($this->arguments[$index])) {
                $arguments[$parameter->name] = PhpValue::toJson($this->arguments[$index], $parameter->type);
            }
        }
        $data = [
            'method' => $this->method->name,
            'arguments' => (object) $arguments,
            'file' => $this->method->class->file,
            'line' => $this->method->getLine(),
        ];
        $type = $this->method->getReturnType();
        if ($this->thrown !== null) {
            $data['threw'] = $this->thrown;
        } elseif ($this->returned !== null && $type !== null && $type->kind !== Kind::Null) {
            $data['returned'] = PhpValue::toJson($this->returned, $type);
            $data['returnedAtLine'] = $this->returnLine;
        }
        return $data;
    }
}
