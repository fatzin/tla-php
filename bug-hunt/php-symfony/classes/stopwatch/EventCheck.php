<?php
namespace Scratch;

use Symfony\Component\Stopwatch\StopwatchEvent;
use TlaPhp\Php\Attribute\{Invariant, Range, Constraint, Ignore};

/** StopwatchEvent with its protected clock (getNow) replaced by a counter the checker advances. */
final class EventCheck extends StopwatchEvent
{
    private float $t = 0.0;
    /** @var list<float> the start times of the open periods, as they should be */
    private array $open = [];
    private int $stopped = 0;
    private float $lastEnd = 0.0;
    private float $firstStart = -1.0;
    private int $ops = 0;
    private float $durationAtLastTick = 0.0;
    private bool $durationShrank = false;
    private bool $wrongPair = false;

    public function __construct()
    {
        parent::__construct(0.0);
    }

    protected function getNow(): float
    {
        return $this->t;
    }

    public function tick(#[Range(1, 2)] int $d): void
    {
        $before = $this->getDuration();
        $this->t += $d;
        if ($this->getDuration() < $before) {
            $this->durationShrank = true;
        }
    }

    public function start(): static
    {
        $this->ops++;
        parent::start();
        $this->open[] = $this->t;
        if ($this->firstStart < 0) {
            $this->firstStart = $this->t;
        }
        return $this;
    }

    public function stop(): static
    {
        $this->ops++;
        parent::stop();
        $expectedStart = array_pop($this->open);
        if ($this->getLastPeriod()->getStartTime() != $expectedStart) {
            $this->wrongPair = true;
        }
        $this->stopped++;
        $this->lastEnd = $this->t;
        return $this;
    }

    // lap() and ensureStopped() call stop() and start() of this class, so the ghost follows them
    public function lap(): static
    {
        return parent::lap();
    }

    public function ensureStopped(): void
    {
        parent::ensureStopped();
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->ops <= 5 && $this->t <= 4;
    }

    #[Invariant]
    public function isStartedMeansOpenPeriods(): bool
    {
        return $this->isStarted() === ($this->open !== []);
    }

    #[Invariant]
    public function everyStoppedPeriodIsListed(): bool
    {
        return count($this->getPeriods()) === $this->stopped;
    }

    #[Invariant]
    public function endTimeIsTheLastStop(): bool
    {
        return $this->stopped === 0 ? $this->getEndTime() == 0 : $this->getEndTime() == $this->lastEnd;
    }

    #[Invariant]
    public function startTimeIsTheEarliestStart(): bool
    {
        return $this->firstStart < 0 ? $this->getStartTime() == 0 : $this->getStartTime() == $this->firstStart;
    }

    #[Invariant]
    public function durationNeverNegativeOrShrinking(): bool
    {
        return $this->getDuration() >= 0 && !$this->durationShrank;
    }

    #[Invariant]
    public function stopClosesTheLastStartedPeriod(): bool
    {
        return !$this->wrongPair;
    }

    #[Invariant]
    public function noPeriodEndsBeforeItStarts(): bool
    {
        foreach ($this->getPeriods() as $p) {
            if ($p->getEndTime() < $p->getStartTime()) {
                return false;
            }
        }
        return true;
    }
}
