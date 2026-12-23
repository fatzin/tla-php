<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * An SMT solver installed by the user, run only when they give its command.
 * What it proves is trusted as it is, and told apart from what TLA-PHP proves.
 */
final readonly class ExternalSolver
{
    /** @param string $command for the shell, as `z3 -smt2`: the name of a file is added at the end */
    public function __construct(public string $command)
    {
    }

    /**
     * @param list<Term> $facts
     * @return bool|null null when it did not answer in time
     */
    public function prove(array $facts, Term $goal, float $seconds): ?bool
    {
        $file = tempnam(sys_get_temp_dir(), 'tla');
        if ($file === false) {
            return false;
        }
        try {
            file_put_contents($file, SmtLib::write($facts, $goal));
            // exec: so that the process that is stopped below is the solver, not the shell.
            $process = proc_open("exec {$this->command} " . escapeshellarg($file), [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
            if ($process === false) {
                return false;
            }
            stream_set_blocking($pipes[1], false);
            $deadline = microtime(true) + $seconds;
            $output = '';
            while (!feof($pipes[1]) && ($left = $deadline - microtime(true)) > 0) {
                $read = [$pipes[1]];
                $write = $except = null;
                if (stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1e6)) > 0) {
                    $output .= fread($pipes[1], 8192);
                }
            }
            $isLate = !feof($pipes[1]);
            fclose($pipes[1]);
            if ($isLate) {
                proc_terminate($process, 9);
            }
            proc_close($process);
            // The answer is a line of its own; an error before it means that part of the file was not read.
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn (string $line) => $line !== ''));
            return $lines === ['unsat'] ? true : ($isLate ? null : false);
        } finally {
            unlink($file);
        }
    }
}
