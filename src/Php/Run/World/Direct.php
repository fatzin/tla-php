<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\Run\Bridge;
use TlaPhp\Php\Run\Interpreter;

/** Does operations at once: for setUp(), and for invariants, which may only look. */
final class Direct implements Bridge
{
    public function __construct(private readonly World $world, private readonly bool $isReadOnly)
    {
    }

    public function call(string $operation, array $arguments, Interpreter $interpreter): mixed
    {
        try {
            $answers = $this->world->apply(0, $operation, $arguments, $this->isReadOnly);
        } catch (NotModelled $error) {
            throw $interpreter->unsupported($error->getMessage());
        }
        if (count($answers) !== 1) {
            throw $interpreter->unsupported('Model::choose() only works in a #[Process]');
        }
        [$answer, $this->world->state] = $answers[0];
        return Replay::give($answer, $interpreter);
    }
}
