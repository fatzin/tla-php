<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\GeneratorRun;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Obj;

/**
 * All that a process has in memory when its application has started and nothing was asked of the model yet, which is
 * the same for each process. A framework takes most of its time to start, and a process is run again from the start for
 * each other answer it gets: that goes on from a copy of this.
 */
final class Snapshot
{
    /** What belongs to the calls that are running. There are none when it is taken. */
    private const array EMPTY = ['running', 'buffers', 'dying', 'guards', 'cloning', 'silence'];
    /** What each process has of its own. */
    private const array OWN = ['bridge', 'home', 'age', 'orphans', 'typedReferences'];

    /**
     * @param list<array{int, Suspended}> $times
     * @param array<string, mixed> $process
     */
    private function __construct(public readonly array $times, private readonly array $process, private readonly Obj $scenario)
    {
    }

    /**
     * Null when the process has something that cannot be copied.
     *
     * @param list<array{int, Suspended}> $times what the process was told of the time so far
     */
    public static function take(Obj $scenario, array $times, Interpreter $interpreter): ?self
    {
        $process = $interpreter->leaveProcess();
        $interpreter->reset();
        try {
            return new self($times, ...self::copy($process, $scenario, $interpreter));
        } catch (NotCopied|PhpSourceError) {
            return null;
        } finally {
            $interpreter->enterProcess($process);
        }
    }

    /** Whether an application that starts at this time would be told the same. */
    public function isAt(int $now): bool
    {
        return array_filter($this->times, static fn (array $time) => $time[0] !== $now) === [];
    }

    /** Puts the process that runs now, which did nothing yet, where the application has started. */
    public function restore(Interpreter $interpreter): Obj
    {
        $seed = $interpreter->natives->seed;
        [$process, $scenario] = self::copy($this->process, $this->scenario, $interpreter);
        $interpreter->enterProcess($process);
        $interpreter->natives->seed = $seed;
        return $scenario;
    }

    /**
     * @param array<string, mixed> $process
     * @return array{array<string, mixed>, Obj}
     */
    private static function copy(array $process, Obj $scenario, Interpreter $interpreter): array
    {
        foreach (self::EMPTY as $name) {
            if ($process[$name] !== [] && $process[$name] !== 0) {
                throw new NotCopied($name);
            }
        }
        if (count($process['unfinished']) > 0) {
            throw new NotCopied('a generator that did not end');
        }
        $copier = new Copier($interpreter, true);
        $numbers = $interpreter->getLambdaIds();
        $living = [];
        foreach ($numbers as $number) {
            $living["lambda{$number}"] = true;
        }
        $made = $process;
        $made['staticVariables'] = array_filter($process['staticVariables'], static fn (string $name) => !str_starts_with($name, 'lambda') || isset($living[$name]), ARRAY_FILTER_USE_KEY);
        $values = ['scenario' => $scenario, 'globals' => $process['globals']?->vars, 'loaders' => $process['autoload']?->getLoaders(), 'orphans' => $process['orphans']->getArrayCopy()];
        foreach (['statics', 'staticVariables', 'superglobals', 'defined', 'errorHandlers', 'exceptionHandlers', 'shutdowns', 'lastError', 'settings'] as $name) {
            $values[$name] = $made[$name];
        }
        $values = $copier->copyArray($values);
        // Those that only refer to each other are destroyed at the end of the process.
        foreach ($process['mortals'] as $object => $_) {
            if ($object instanceof GeneratorRun) {
                $object->isDone || throw new NotCopied('a generator that did not end');
                continue;
            }
            $copier->copyObject($object);
        }
        $copier->copyWeak();
        $copier->watch();
        foreach ($copier->lambdas as [$lambda, $copy]) {
            if (isset($numbers[$lambda]) && array_key_exists("lambda{$numbers[$lambda]}", $values['staticVariables'])) {
                $values['staticVariables']['lambda' . $interpreter->identify($copy)] = $values['staticVariables']["lambda{$numbers[$lambda]}"];
                unset($values['staticVariables']["lambda{$numbers[$lambda]}"]);
            }
        }
        $now = $interpreter->leaveProcess();
        foreach (self::OWN as $name) {
            $made[$name] = $now[$name];
        }
        // In the order they were made, which is that of their destructors.
        foreach (['mortals', 'proxies', 'identities'] as $name) {
            $made[$name] = new \WeakMap();
            foreach ($process[$name] as $object => $value) {
                $copy = $object instanceof Obj ? $copier->findCopy($object) : null;
                if ($copy !== null) {
                    $made[$name][$copy] = $value;
                }
            }
        }
        $made['unfinished'] = new \SplObjectStorage();
        $made['orphans']->exchangeArray($values['orphans']);
        if ($process['globals'] !== null) {
            $made['globals'] = clone $process['globals'];
            $made['globals']->vars = $values['globals'];
        }
        if ($process['autoload'] !== null) {
            $made['autoload'] = $process['autoload']->copy($values['loaders']);
        }
        [$scenario, $made['current'], $made['place']] = [$values['scenario'], null, null];
        unset($values['scenario'], $values['globals'], $values['loaders'], $values['orphans']);
        $made['#natives'] = $interpreter->natives->copyProcess($process['#natives']);
        return [[...$made, ...$values], $scenario];
    }
}
