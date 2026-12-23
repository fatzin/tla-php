<?php
namespace Scratch;

use Symfony\Component\Stopwatch\Stopwatch;
use TlaPhp\Php\Attribute\{Invariant, Constraint};

/** Stopwatch::stopSection() has a guard with its own message for "no section is open": which one do callers get? */
final class StopMessageCheck
{
    private Stopwatch $sw;
    private int $depth = 0;
    private int $ops = 0;
    private string $lastMessage = '';
    private bool $wrongMessage = false;

    public function __construct()
    {
        $this->sw = new Stopwatch();
    }

    public function open(): void
    {
        $this->ops++;
        $this->sw->openSection();
        $this->depth++;
    }

    public function stop(): void
    {
        $this->ops++;
        try {
            $this->sw->stopSection('s');
            $this->depth--;
        } catch (\LogicException $e) {
            $this->lastMessage = $e->getMessage();
            if ($this->depth === 0 && $this->lastMessage !== 'There is no started section to stop.') {
                $this->wrongMessage = true;
            }
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->ops <= 3;
    }

    // Stopwatch.php: "if (1 == \count($this->activeSections)) throw new \LogicException('There is no started section to stop.')"
    #[Invariant]
    public function theGuardMessageIsTheOneCallersGet(): bool
    {
        return !$this->wrongMessage;
    }
}
