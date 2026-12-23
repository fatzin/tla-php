<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Support\MessageBag;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

/**
 * The real Illuminate\Support\MessageBag. Documented: add() stores a message under a key unless the same
 * message is already there; count() is the number of messages; all() lists every message; first()
 * gives the first message of a key; merge() adds the messages of another bag or array.
 * $added is the model: what every call of add() was given, so that each must be in the bag afterwards.
 */
final class MessageBagMergeCheck extends MessageBag
{
    /** @var list<string> the messages passed to add(), as 'key:message' */
    private array $added = [];

    public function add(#[Values('k')] $key, #[Values('a', '10', '1e1', '1.0', '1')] $message)
    {
        $this->added[] = $key . ':' . $message;
        return parent::add($key, $message);
    }

    public function mergeLists(#[Values('k', 'j')] string $key, #[Values('a', '10')] string $message): void
    {
        $this->merge([$key => [$message]]);
    }

    #[Ignore('driven through addEach')] public function addIf($boolean, $key, $message) { return parent::addIf($boolean, $key, $message); }
    #[Ignore('driven through mergeLists')] public function merge($messages) { return parent::merge($messages); }
    #[Ignore('not used here')] public function forget($key) { return parent::forget($key); }
    #[Ignore('not used here')] public function setFormat($format = ':message') { return parent::setFormat($format); }
    #[Ignore('read only')] public function has($key) { return parent::has($key); }
    #[Ignore('read only')] public function hasAny($keys = []) { return parent::hasAny($keys); }
    #[Ignore('read only')] public function missing($key) { return parent::missing($key); }
    #[Ignore('read only')] public function first($key = null, $format = null) { return parent::first($key, $format); }
    #[Ignore('read only')] public function get($key, $format = null) { return parent::get($key, $format); }
    #[Ignore('read only')] public function all($format = null) { return parent::all($format); }
    #[Ignore('read only')] public function unique($format = null) { return parent::unique($format); }
    #[Ignore('read only')] public function toPrettyJson(int $options = 0) { return parent::toPrettyJson($options); }

    #[Constraint]
    public function small(): bool
    {
        return count($this->added) <= 3 && $this->count() <= 4;
    }

    #[Invariant]
    public function everyAddedMessageIsInTheBag(): bool
    {
        foreach ($this->added as $entry) {
            [$key, $message] = explode(':', $entry, 2);
            if (!in_array($message, $this->messages[$key] ?? [], true)) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function countIsTheNumberOfMessages(): bool
    {
        $n = 0;
        foreach ($this->messages as $messages) {
            $n += count($messages);
        }
        return $this->count() === $n;
    }

    #[Invariant]
    public function noMessageTwiceUnderAKey(): bool
    {
        foreach ($this->messages as $messages) {
            if (count($messages) !== count(array_unique($messages, SORT_REGULAR))) {
                return false;
            }
        }
        return true;
    }
}
