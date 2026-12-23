<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Cli\Application;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;
use TlaPhp\Syntax\Extents;

/**
 * What `tla check` and `Tla::checkSpecification()` both do: reads a specification and searches its states.
 * The second one makes an object of it in Php\SpecificationReport, which `tla check` does not load.
 */
final class SpecificationCheck
{
    /** What was read, once run() has read it. */
    public ?Model $model = null;

    public function __construct(
        public readonly string $file,
        private readonly ?string $config,
        public readonly ?bool $checkDeadlock,
        private readonly int $workers,
        public readonly ?Simulation $simulation,
        public readonly int $seed,
        public readonly CheckOptions $options,
    ) {
    }

    /**
     * @param \Closure(string): void $output receives each line of the report
     * @param \Closure(string): void $print receives what the specification prints
     * @param (\Closure(Model): void)|null $onRead called instead of printing the first line, when the modules were read
     * @throws TlaError when the specification or its configuration cannot be used
     */
    public function run(\Closure $output, \Closure $print, ?\Closure $onRead = null): CheckResult
    {
        $needsExtents = $this->options->coverage !== null || $this->options->dump !== null || $this->options->traceFiles !== [] || $this->options->isTool;
        $this->model = Model::load($this->file, $this->config, $print, $needsExtents ? new Extents() : null);
        $this->model->evaluator->randomness = new Randomness($this->seed);
        $onRead === null
            ? $output('TLA-PHP ' . Application::VERSION . ', checking ' . $this->model->module->name . " with seed {$this->seed} (a TLC-compatible model checker)")
            : $onRead($this->model);
        return (new ModelChecker($this->model, $output, $this->checkDeadlock, $this->workers, $this->simulation, $this->options))->run();
    }
}
