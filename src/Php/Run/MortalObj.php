<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * An object whose class has a destructor. The host frees it when nothing in the
 * interpreted program refers to it any more, and that is when PHP would call it.
 */
class MortalObj extends Obj
{
    private int $age;
    public bool $isDestroyed = false;
    /** @var \ArrayObject<int, MortalObj> the list of its process, for when the host finds it in a cycle by itself */
    private \ArrayObject $orphans;

    /** @param array<string, mixed> $props */
    public function __construct(string $class, array $props, private readonly Interpreter $interpreter)
    {
        parent::__construct($class, $props);
        $this->age = $interpreter->age;
        $this->orphans = $interpreter->orphans;
        $interpreter->remember($this);
    }

    public function __clone()
    {
        $this->age = $this->interpreter->age;
        $this->orphans = $this->interpreter->orphans;
        $this->isDestroyed = false;
        $this->interpreter->remember($this);
    }

    public function __destruct()
    {
        if ($this->isDestroyed) {
            return;
        }
        if (gc_status()['running'] && !$this->interpreter->collects) {
            // The host looks for cycles when it likes, also while another process runs. The destructor waits for the program
            // to ask for it, or for the end of its process, so that each run is the same.
            if (!$this instanceof FiberObj) {
                $this->orphans[] = $this;
            }
        } elseif ($this->age === $this->interpreter->age) {
            $this->isDestroyed = true;
            $this->interpreter->bury($this);
        }
    }
}
