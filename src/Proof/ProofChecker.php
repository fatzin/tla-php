<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

use TlaPhp\Proof\Prover\Search;

/** Checks the obligations of a proof, in several processes when asked to. */
final class ProofChecker
{
    /** The ways of proving that `--method` chooses from. */
    public const array METHODS = ['search', 'temporal', 'solver'];

    /** How many were known from an earlier run. */
    public int $known = 0;

    /**
     * @param float $seconds for each way of proving an obligation
     * @param list<string> $methods some of METHODS
     * @param ExternalSolver|null $solver what to ask when nothing else worked
     */
    public function __construct(
        private readonly float $seconds = 10.0,
        private readonly int $workers = 1,
        private readonly array $methods = self::METHODS,
        private readonly ?ExternalSolver $solver = null,
        private readonly ?ProofCache $cache = null,
    ) {
    }

    public function check(Obligation $obligation): Verdict
    {
        if ($obligation->goal === null) {
            return $obligation->isOmitted ? Verdict::Omitted : Verdict::Unchecked;
        }
        return Term::forgetting(fn (): Verdict => $this->prove($obligation, $obligation->goal));
    }

    private function prove(Obligation $obligation, Term $goal): Verdict
    {
        $simplifier = new Simplifier();
        $facts = [];
        $lasting = [];
        $level = $goal->level;
        foreach ($obligation->facts as $fact) {
            if ($fact->formula !== null) {
                $formula = $obligation->expandsEnabled ? self::expandEnabled($fact->formula) : $fact->formula;
                $facts[] = $formula;
                $lasting[] = $fact->getTemporal();
                $level = max($level, $formula->level);
            }
        }
        $plain = $goal;
        $goal = $obligation->expandsEnabled ? self::expandEnabled($goal) : $goal;
        $isTimeout = false;
        // Without being asked, ENABLED is only looked into when nothing else worked.
        $expanded = $obligation->expandsEnabled ? [] : array_map(self::expandEnabled(...), [...$facts, $goal]);
        // An action is only about two states, so logic about more helps when the goal or a fact has it.
        $ways = $obligation->isTemporal ? ['temporal', 'search'] : ($level === 3 ? ['search', 'temporal'] : ['search']);
        if ($expanded !== [] && $expanded !== [...$facts, $goal]) {
            $ways[] = 'expanded';
        }
        $ways = array_filter($ways, fn (string $way) => in_array($way === 'expanded' ? 'search' : $way, $this->methods, true));
        if ($this->solver !== null && in_array('solver', $this->methods, true)) {
            $ways[] = 'solver';
        }
        foreach ($ways as $way) {
            $result = match ($way) {
                'temporal' => (new Temporal($simplifier))->prove($lasting, $plain, $this->seconds),
                'search' => (new Search($simplifier))->prove($facts, $goal, $this->seconds),
                'expanded' => (new Search($simplifier))->prove(array_slice($expanded, 0, -1), end($expanded), $this->seconds),
                'solver' => $this->solver->prove(array_map($simplifier->simplify(...), $facts), $simplifier->simplify($goal), $this->seconds),
            };
            if ($result === true) {
                return $way === 'solver' ? Verdict::Solved : Verdict::Proved;
            }
            $isTimeout = $isTimeout || $result === null;
        }
        return $isTimeout ? Verdict::Timeout : Verdict::Unproved;
    }

    /** Replaces ENABLED A by `\E x' : A`, for the variables that A has and when it has no opaque action. */
    private static function expandEnabled(Term $term): Term
    {
        if (!$term->isModal) {
            return $term;
        }
        if ($term->op === 'enabled' && !$term->args[0]->isModal) {
            $variables = [];
            if (self::collectPrimed($term->args[0], $variables)) {
                $action = $term->args[0];
                foreach ($variables as $variable) {
                    $action = Term::bind('exists', $variable, $action);
                }
                return $action;
            }
            return $term;
        }
        if ($term->binds !== 0) {
            $hole = Term::make('cst', [], "#{$term->id}");
            $args = array_map(self::expandEnabled(...), array_slice($term->args, 0, -1));
            return Term::bind($term->op, $hole, self::expandEnabled($term->open($hole)), $args);
        }
        return $term->with(array_map(self::expandEnabled(...), $term->args));
    }

    /** @param array<int, Term> $variables */
    private static function collectPrimed(Term $term, array &$variables): bool
    {
        if ($term->op === 'var' && $term->level === 2) {
            $variables[$term->id] = $term;
        } elseif ($term->op === 'opr' && $term->name[0] !== '0' && ($term->level === 2 || str_ends_with($term->name, "'"))) {
            return false;
        }
        foreach ($term->args as $arg) {
            if (!self::collectPrimed($arg, $variables)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Checks all, and tells of each as soon as it is known.
     *
     * @param list<Obligation> $obligations
     * @param \Closure(int, Verdict): void $report given the position of the obligation
     */
    public function checkAll(array $obligations, \Closure $report): void
    {
        if ($this->cache === null) {
            $this->checkEach($obligations, $report);
            return;
        }
        $left = [];
        foreach ($obligations as $index => $obligation) {
            $verdict = $obligation->goal === null ? null : $this->cache->find($obligation);
            if ($verdict === null) {
                $left[] = $index;
            } else {
                $this->known++;
                $report($index, $verdict);
            }
        }
        $this->checkEach(array_map(static fn (int $index) => $obligations[$index], $left), function (int $position, Verdict $verdict) use ($left, $obligations, $report): void {
            $this->cache->add($obligations[$left[$position]], $verdict);
            $report($left[$position], $verdict);
        });
    }

    /**
     * @param list<Obligation> $obligations
     * @param \Closure(int, Verdict): void $report
     */
    private function checkEach(array $obligations, \Closure $report): void
    {
        $workers = min($this->workers, count($obligations));
        if ($workers < 2 || !function_exists('pcntl_fork')) {
            foreach ($obligations as $index => $obligation) {
                $report($index, $this->check($obligation));
            }
            return;
        }
        $children = [];
        $streams = [];
        for ($worker = 0; $worker < $workers; $worker++) {
            [$mine, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($mine);
                while (($job = fread($theirs, 16)) !== false && $job !== '') {
                    $index = (int) $job;
                    fwrite($theirs, $index . ' ' . $this->check($obligations[$index])->value . "\n");
                }
                // No destructor or output buffer of the parent may run here.
                posix_kill(posix_getpid(), SIGKILL);
            }
            fclose($theirs);
            $children[] = $pid;
            $streams[$worker] = $mine;
        }
        $next = 0;
        $busy = [];
        $total = count($obligations);
        foreach ($streams as $worker => $stream) {
            $busy[$worker] = $next;
            fwrite($stream, str_pad((string) $next++, 16));
        }
        while ($busy !== []) {
            $ready = array_intersect_key($streams, $busy);
            $write = $except = null;
            if (stream_select($ready, $write, $except, null) === false) {
                continue;
            }
            foreach ($ready as $worker => $stream) {
                $line = fgets($stream);
                $index = $busy[$worker];
                unset($busy[$worker]);
                if ($line === false) {
                    // The process died, for instance for lack of memory.
                    $report($index, Verdict::Timeout);
                    unset($streams[$worker]);
                    continue;
                }
                $report($index, Verdict::from(trim(substr($line, strpos($line, ' ') + 1))));
                if ($next < $total) {
                    $busy[$worker] = $next;
                    fwrite($stream, str_pad((string) $next++, 16));
                }
            }
        }
        foreach ($streams as $stream) {
            fclose($stream);
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        for (; $next < $total; $next++) {
            $report($next, $this->check($obligations[$next]));
        }
    }
}
