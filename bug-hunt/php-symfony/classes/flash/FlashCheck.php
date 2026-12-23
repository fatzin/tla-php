<?php
namespace Scratch;

use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use TlaPhp\Php\Attribute\{Invariant, Range, Values, Constraint, Ignore};

final class FlashCheck extends AutoExpireFlashBag
{
    /** the "session" array the bag works on, as SessionBagProxy passes it */
    private array $storage = [];
    private int $requests = 0;

    public function __construct()
    {
        parent::__construct();
        $this->initialize($this->storage);
    }

    #[Ignore('called by nextRequest() with the session array')]
    public function initialize(array &$flashes): void
    {
        parent::initialize($flashes);
    }

    public function setAll(#[Values([], ['a' => ['x']])] array $messages): void
    {
        parent::setAll($messages);
    }

    public function setName(#[Values('flashes', 'other')] string $name): void
    {
        parent::setName($name);
    }

    public function nextRequest(): void
    {
        $this->requests++;
        $this->initialize($this->storage);
    }

    public function add(#[Values('a', 'b')] string $type, #[Values('x', 'y')] mixed $message): void
    {
        parent::add($type, $message);
    }

    public function set(#[Values('a', 'b')] string $type, #[Values('x', ['x', 'y'])] string|array $messages): void
    {
        parent::set($type, $messages);
    }

    public function get(#[Values('a', 'b')] string $type, #[Values([], ['d'])] array $default = []): array
    {
        return parent::get($type, $default);
    }

    public function all(): array
    {
        return parent::all();
    }

    public function clear(): mixed
    {
        return parent::clear();
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->requests <= 2;
    }

    // after initialize the new list is empty: nothing is displayed twice
    #[Invariant]
    public function keysMatchPeekAll(): bool
    {
        return $this->keys() === array_keys($this->peekAll());
    }
}
