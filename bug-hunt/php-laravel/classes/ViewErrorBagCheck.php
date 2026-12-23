<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Support\{MessageBag, ViewErrorBag};
use TlaPhp\Php\Attribute\{Ignore, Invariant, Values};

/**
 * The real ViewErrorBag. Docblock of __call(): "Dynamically call methods on the default bag"; the class holds named
 * bags of messages. Model: what was added through $errors->add() must be in the default bag afterwards.
 */
final class ViewErrorBagCheck extends ViewErrorBag
{
    /** @var list<string> */
    private array $added = [];

    public function putBag(#[Values('default', 'login')] string $name): void
    {
        $this->put($name, new MessageBag());
    }

    public function addMessage(#[Values('m1', 'm2')] string $message): void
    {
        $this->add('email', $message);
        $this->added[] = $message;
    }

    #[Ignore('driven through putBag()')] public function put($key, \Illuminate\Contracts\Support\MessageBag $bag) { return parent::put($key, $bag); }
    #[Ignore('read only')] public function hasBag($key = 'default') { return parent::hasBag($key); }
    #[Ignore('read only')] public function getBag($key) { return parent::getBag($key); }
    #[Ignore('read only')] public function __get($key) { return parent::__get($key); }
    #[Ignore('not used here')] public function __set($key, $value) { parent::__set($key, $value); }

    #[Invariant]
    public function everyMessageAddedToTheErrorsIsKept(): bool
    {
        foreach ($this->added as $message) {
            $kept = ($this->bags['default'] ?? null)?->get('email') ?? [];
            if (!in_array($message, $kept, true)) {
                return false;
            }
        }
        return true;
    }
}
