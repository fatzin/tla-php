<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Error\TlaConfigError;

/**
 * The file of -dump: every state found, or with `dot` the state graph for
 * GraphViz, both as TLC writes them. A state of the graph is named by the first
 * 64 bits of its fingerprint.
 */
final class StateDump
{
    public const array OPTIONS = ['colorize', 'actionlabels', 'snapshot', 'constrained', 'stuttering', 'strict'];
    private const int BUFFER = 1 << 20;

    public readonly string $path;
    /** @var resource|null */
    private $file = null;
    private string $buffer = '';
    private int $written = 0;
    /** @var array<string, int> color of each action */
    private array $colors = [];
    /** @var array<int, string> the states of each level, as GraphViz ranks them */
    private array $ranks = [];
    /** @var array<string, true>|null the steps written, with `strict` */
    private ?array $steps;
    private float $snapped = 0.0;

    /** @param list<string>|null $options some of OPTIONS for a graph, null for a list of states */
    public function __construct(string $path, private readonly ?array $options = null)
    {
        $extension = $options === null ? '.dump' : '.dot';
        $this->path = str_ends_with($path, $extension) ? $path : $path . $extension;
        $this->steps = $this->has('strict') ? [] : null;
    }

    public function open(): void
    {
        $this->file = @fopen($this->path, 'w') ?: throw new TlaConfigError("Cannot write {$this->path}, the file for the states (-dump)");
        if ($this->options !== null) {
            $this->write("strict digraph DiskGraph {\nnode [shape=box,style=rounded]\n" . ($this->has('colorize') ? "edge [colorscheme=\"paired12\"]\n" : '')
                . "nodesep=0.35;\nsubgraph cluster_graph {\ncolor=\"white\";\n");
        }
    }

    /** Whether states that a constraint excludes are written too. */
    public function hasExcludedStates(): bool
    {
        return $this->has('constrained');
    }

    public function isGraph(): bool
    {
        return $this->options !== null;
    }

    public function hasStuttering(): bool
    {
        return $this->has('stuttering');
    }

    public function addInitialState(string $fingerprint, string $state): void
    {
        if ($this->options === null) {
            $this->addToList($state);
            return;
        }
        $this->write(self::nameOf($fingerprint) . ' [label="' . self::quote($state) . "\",style = filled]\n");
        $this->rank($fingerprint, 1);
    }

    /**
     * A step to a state.
     *
     * @param string|null $state the state it leads to, as printed, when it was not written yet
     * @param string|null $tooltip the same without ALIAS
     * @param string|null $constraint where the constraint that excludes the state is
     */
    public function addStep(string $from, string $to, string $action, int $level, ?string $state, ?string $tooltip = null, ?string $constraint = null): void
    {
        if ($this->options === null) {
            if ($state !== null) {
                $this->addToList($state);
            }
            return;
        }
        [$source, $target] = [self::nameOf($from), self::nameOf($to)];
        if ($this->steps === null || !isset($this->steps["{$source} {$target}"])) {
            if ($this->steps !== null) {
                $this->steps["{$source} {$target}"] = true;
            }
            $color = 'black';
            if ($this->has('colorize')) {
                // The palette has 12 colors.
                $color = $this->colors[$action] ??= (count($this->colors) + 1) % 12 + 1;
            }
            $label = ($this->has('actionlabels') ? self::quote($action) : '') . ($constraint === null ? '' : "\n{$constraint}");
            $this->write("{$source} -> {$target} [label=\"{$label}\",color=\"{$color}\",fontcolor=\"{$color}\"];\n");
        }
        if ($state !== null) {
            $this->write("{$target} [label=\"" . self::quote($state) . '",tooltip="' . self::quote($tooltip ?? $state) . '"' . ($constraint === null ? '' : ',style = filled, fillcolor=lightyellow') . "];\n");
            if ($constraint === null) {
                $this->rank($to, $level);
            }
            if ($this->has('snapshot') && microtime(true) - $this->snapped > 1.0) {
                $this->snapshot();
            }
        }
    }

    /** The step that changes nothing, which every state allows. */
    public function addStuttering(string $fingerprint): void
    {
        $name = self::nameOf($fingerprint);
        $this->write("{$name} -> {$name} [style=\"dashed\",color=\"lightgray\"];\n");
    }

    public function close(): void
    {
        if ($this->file === null) {
            return;
        }
        if ($this->options !== null) {
            if ($this->has('snapshot')) {
                $this->snapshot();
            }
            $this->write($this->ending());
        }
        $this->flush();
        fclose($this->file);
        $this->file = null;
    }

    private function has(string $option): bool
    {
        return in_array($option, $this->options ?? [], true);
    }

    private function addToList(string $state): void
    {
        $this->write('State ' . ++$this->written . ":\n{$state}\n");
    }

    private function rank(string $fingerprint, int $level): void
    {
        $this->ranks[$level] = ($this->ranks[$level] ?? '') . self::nameOf($fingerprint) . ';';
    }

    /** What the graph looks like so far, in a file of its own. */
    private function snapshot(): void
    {
        $this->snapped = microtime(true);
        $this->flush();
        $path = substr($this->path, 0, -4) . '_snapshot.dot';
        if (@copy($this->path, $path)) {
            @file_put_contents($path, $this->ending(), FILE_APPEND);
        }
    }

    private function ending(): string
    {
        ksort($this->ranks);
        $text = '';
        foreach ($this->ranks as $names) {
            $text .= "{rank = same; {$names}}\n";
        }
        $text .= "}\n";
        if (count($this->colors) > 1) {
            $text .= "subgraph cluster_legend {graph[style=bold];label = \"Next State Actions\" style=\"solid\"\nnode [ labeljust=\"l\",colorscheme=\"paired12\",style=filled,shape=record ]\n";
            foreach ($this->colors as $action => $color) {
                $text .= '"' . self::quote((string) $action) . '" [label="' . self::quote((string) $action) . "\",fillcolor={$color}]\n";
            }
            $text .= '}';
        }
        return "{$text}}";
    }

    private static function nameOf(string $fingerprint): string
    {
        return (string) unpack('q', $fingerprint)[1];
    }

    private static function quote(string $text): string
    {
        return strtr(trim($text), ['\\' => '\\\\', '"' => '\"', "\n" => '\n']);
    }

    private function write(string $text): void
    {
        $this->buffer .= $text;
        if (strlen($this->buffer) > self::BUFFER) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->file !== null) {
            fwrite($this->file, $this->buffer);
        }
        $this->buffer = '';
    }
}
