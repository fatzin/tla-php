<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/**
 * Remembers what was proved, in a file, so that the next run does not prove it again.
 *
 * An obligation is known by a hash of everything that its proof may use: the
 * facts, the goal and how they are to be read, with the code of the prover.
 * Change any of them and it is another obligation.
 */
final class ProofCache
{
    /** @var array<string, string> by hash: nothing, or the solver that proved it */
    private array $known = [];
    private readonly string $version;

    /** @param string $solver the command of the external solver in use, whose proofs count too; empty when none */
    public function __construct(private readonly string $file, private readonly string $solver = '')
    {
        $sources = '';
        foreach ([...glob(__DIR__ . '/*.php') ?: [], ...glob(__DIR__ . '/Prover/*.php') ?: []] as $path) {
            $sources .= hash_file('sha256', $path);
        }
        $this->version = hash('sha256', $sources);
        foreach (is_file($file) ? explode("\n", (string) @file_get_contents($file)) : [] as $line) {
            // A line that was not written whole is not one of these.
            if (preg_match('/^([0-9a-f]{64}) (.*);$/', $line, $match) === 1) {
                $this->known[$match[1]] = $match[2];
            }
        }
    }

    public function find(Obligation $obligation): ?Verdict
    {
        $solver = $this->known[$this->getKey($obligation)] ?? null;
        return match (true) {
            $solver === null => null,
            $solver === '' => Verdict::Proved,
            default => $solver === hash('sha256', $this->solver) ? Verdict::Solved : null,
        };
    }

    public function add(Obligation $obligation, Verdict $verdict): void
    {
        if ($verdict === Verdict::Proved || $verdict === Verdict::Solved) {
            $directory = dirname($this->file);
            if (is_dir($directory) || @mkdir($directory, 0o777, true) || is_dir($directory)) {
                // The first newline ends a line that another run may have left unfinished.
                // When the file cannot be written, the next run is only slower.
                @file_put_contents($this->file, "\n" . $this->getKey($obligation) . ' ' . ($verdict === Verdict::Solved ? hash('sha256', $this->solver) : '') . ';', FILE_APPEND | LOCK_EX);
            }
        }
    }

    public function clear(): void
    {
        $this->known = [];
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    private function getKey(Obligation $obligation): string
    {
        $written = [];
        $names = [];
        $lines = [$this->version, (int) $obligation->isTemporal . (int) $obligation->expandsEnabled];
        foreach ($obligation->facts as $fact) {
            if ($fact->formula !== null) {
                $lines[] = 'fact ' . (int) $fact->isValid . ' ' . self::write($fact->formula, $lines, $written, $names);
            }
        }
        $lines[] = 'goal ' . self::write($obligation->goal, $lines, $written, $names);
        return hash('sha256', implode("\n", $lines));
    }

    /**
     * Writes a term, each part once, and returns its number.
     *
     * @param list<string> $lines
     * @param array<int, int> $written numbers by id
     * @param array<string, int> $names
     */
    private static function write(Term $term, array &$lines, array &$written, array &$names): int
    {
        if (isset($written[$term->id])) {
            return $written[$term->id];
        }
        $args = [];
        foreach ($term->args as $arg) {
            $args[] = self::write($arg, $lines, $written, $names);
        }
        // The numbers that tell apart constants (`x~12`) and instances (`M#345!`) change with the rest of the module.
        $name = !in_array($term->op, ['cst', 'opr'], true) ? $term->name : preg_replace_callback('/~\d+|#\d+!/', static function (array $match) use (&$names): string {
            $names[$match[0]] ??= count($names);
            return $match[0][0] . $names[$match[0]];
        }, $term->name);
        $lines[] = serialize([$term->op, $name, $term->binds, $args]);
        return $written[$term->id] = count($written);
    }
}
