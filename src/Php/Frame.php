<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** Where the body being translated returns, throws and leaves loops to. */
final readonly class Frame
{
    /**
     * @param Term|null $object the object `$this` stands for; null in a static method
     * @param \Closure(?Term, Env, int): Tree $onReturn the value (null for none), and the line
     * @param \Closure(string, Env, int, string): Tree $onThrow the exception's class, the line, the file
     * @param (\Closure(Env): Tree)|null $onBreak
     * @param (\Closure(Env): Tree)|null $onContinue
     */
    public function __construct(
        public ClassInfo $class,
        public ?Term $object,
        public ?Type $returnType,
        public \Closure $onReturn,
        public \Closure $onThrow,
        public ?\Closure $onBreak = null,
        public ?\Closure $onContinue = null,
    ) {
    }

    public function inLoop(\Closure $onBreak, \Closure $onContinue): self
    {
        return new self($this->class, $this->object, $this->returnType, $this->onReturn, $this->onThrow, $onBreak, $onContinue);
    }

    public function withOnThrow(\Closure $onThrow): self
    {
        return new self($this->class, $this->object, $this->returnType, $this->onReturn, $onThrow, $this->onBreak, $this->onContinue);
    }
}
