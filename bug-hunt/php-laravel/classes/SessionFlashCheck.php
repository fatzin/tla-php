<?php

declare(strict_types=1);

namespace {
    interface SessionHandlerInterface
    {
        public function open(string $path, string $name): bool;
        public function close(): bool;
        public function read(string $id): string|false;
        public function write(string $id, string $data): bool;
        public function destroy(string $id): bool;
        public function gc(int $max_lifetime): int|false;
    }
}

namespace Checks {

use Illuminate\Session\Store;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

final class NullHandler implements \SessionHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $max_lifetime): int|false { return 0; }
}

/**
 * The real Illuminate\Session\Store. Documented (session docs): flash() data is available in the next
 * request and then deleted; now() only in this one; reflash() and keep() keep it for one more request;
 * ageFlashData() is what Store::save() does at the end of every request.
 * $state is the model, one word per key: new (flashed), old (available now, deleted at the next ageing),
 * kept (put), absent.
 */
class SessionFlashCheck extends Store
{
    /** @var array<string, string> */
    protected array $state = ['a' => 'absent'];

    public function __construct()
    {
        parent::__construct('s', new NullHandler(), str_repeat('a', 40));
    }

    /** @var int > 0 while one of the overrides below is running: its calls to the others are the real class's own */
    protected int $inside = 0;

    public function put(#[Values('a')] $key, #[Values(1)] $value = null)
    {
        if ($this->inside > 0) {
            parent::put($key, $value);
            return;
        }
        if (isset($this->state[$key])) {
            if ($this->state[$key] !== 'absent' && $this->state[$key] !== 'kept') {
                // a key that was flashed stays on the lists of flash data until it is aged out, also after forget()
                return;
            }
            $this->state[$key] = 'kept';
        }
        parent::put($key, $value);
    }

    public function flash(#[Values('a')] $key, #[Values(1)] $value = true)
    {
        if (in_array($this->state[$key], ['ghost-new', 'ghost-old'], true)) {
            return;
        }
        $this->inside++;
        parent::flash($key, $value);
        $this->inside--;
        $this->state[$key] = 'new';
    }

    public function now(#[Values('a')] $key, #[Values(1)] $value = 1)
    {
        if (in_array($this->state[$key], ['new', 'ghost-new', 'ghost-old'], true)) {
            return; // see SessionFlashStale: a key that is on the other list is not what the model describes
        }
        $this->inside++;
        parent::now($key, $value);
        $this->inside--;
        $this->state[$key] = 'old';
    }

    public function reflash()
    {
        $this->inside++;
        parent::reflash();
        $this->inside--;
        foreach ($this->state as $key => $state) {
            if ($state === 'old' || $state === 'ghost-old') {
                $this->state[$key] = $state === 'old' ? 'new' : 'ghost-new';
            }
        }
    }

    public function keep(#[Values('a')] $keys = null)
    {
        if (!in_array($this->state[$keys], ['old', 'new'], true)) {
            return; // keep() is for flash data that is there
        }
        $this->inside++;
        parent::keep($keys);
        $this->inside--;
        $this->state[$keys] = 'new';
    }

    /** Not the real one: the stub of Arr has no forget(), so this does what Arr::forget() does for keys without a dot. */
    public function forget(#[Values('a')] $keys)
    {
        foreach ((array) $keys as $key) {
            if ($this->inside === 0 && isset($this->state[$key])) {
                $this->state[$key] = match ($this->state[$key]) {
                    'new' => 'ghost-new',
                    'old' => 'ghost-old',
                    default => $this->state[$key] === 'kept' ? 'absent' : $this->state[$key],
                };
            }
            unset($this->attributes[$key]);
        }
    }

    public function flush()
    {
        $this->inside++;
        parent::flush();
        $this->inside--;
        $this->state = ['a' => 'absent'];
    }

    public function ageFlashData()
    {
        $this->inside++;
        parent::ageFlashData();
        $this->inside--;
        foreach ($this->state as $key => $state) {
            $this->state[$key] = match ($state) {
                'old', 'ghost-old' => 'absent',
                'new' => 'old',
                'ghost-new' => 'ghost-old',
                default => $state,
            };
        }
    }

    #[Ignore('serialize() is not modelled; save() is ageFlashData() plus the handler')] public function save() { parent::save(); }
    #[Ignore('uses the clock')] public function passwordConfirmed() { parent::passwordConfirmed(); }
    public function flush()
    {
        $this->state = ['a' => 'absent'];
        parent::flush();
    }

    #[Ignore('not part of the flash model')] public function start() { return parent::start(); }
    #[Ignore('not part of the flash model')] public function invalidate() { return parent::invalidate(); }
    #[Ignore('not part of the flash model')] public function regenerate($destroy = false) { return parent::regenerate($destroy); }
    #[Ignore('not part of the flash model')] public function migrate($destroy = false) { return parent::migrate($destroy); }
    #[Ignore('not part of the flash model')] public function regenerateToken() { parent::regenerateToken(); }
    #[Ignore('not part of the flash model')] public function setHandler(\SessionHandlerInterface $handler) { parent::setHandler($handler); }
    #[Ignore('not part of the flash model')] public function setRequestOnHandler($request) { parent::setRequestOnHandler($request); }
    #[Ignore('not part of the flash model')] public function setExists($value) { parent::setExists($value); }
    #[Ignore('uses the cache')] public function cache() { return parent::cache(); }
    #[Ignore('read only')] public function has($key) { return parent::has($key); }
    #[Ignore('not part of the flash model')] public function exists($key) { return parent::exists($key); }
    #[Ignore('not part of the flash model')] public function missing($key) { return parent::missing($key); }
    #[Ignore('not part of the flash model')] public function hasAny($key) { return parent::hasAny($key); }
    #[Ignore('not part of the flash model')] public function get($key, $default = null) { return parent::get($key, $default); }
    #[Ignore('not part of the flash model')] public function pull($key, $default = null) { return parent::pull($key, $default); }
    #[Ignore('not part of the flash model')] public function remember($key, \Closure $callback) { return parent::remember($key, $callback); }
    #[Ignore('not part of the flash model')] public function push($key, $value) { parent::push($key, $value); }
    #[Ignore('not part of the flash model')] public function increment($key, $amount = 1) { return parent::increment($key, $amount); }
    #[Ignore('not part of the flash model')] public function decrement($key, $amount = 1) { return parent::decrement($key, $amount); }
    #[Ignore('not part of the flash model')] public function remove($key) { return parent::remove($key); }
    #[Ignore('not part of the flash model')] public function only(array $keys) { return parent::only($keys); }
    #[Ignore('not part of the flash model')] public function except(array $keys) { return parent::except($keys); }
    #[Ignore('not part of the flash model')] public function replace(array $attributes) { parent::replace($attributes); }
    #[Ignore('not part of the flash model')] public function flashInput(array $value) { parent::flashInput($value); }
    #[Ignore('not part of the flash model')] public function setName($name) { parent::setName($name); }
    #[Ignore('not part of the flash model')] public function setId($id) { parent::setId($id); }
    #[Ignore('not part of the flash model')] public function isValidId($id) { return parent::isValidId($id); }
    #[Ignore('not part of the flash model')] public function setPreviousUrl($url) { parent::setPreviousUrl($url); }
    #[Ignore('not part of the flash model')] public function setPreviousRoute($route) { parent::setPreviousRoute($route); }

    #[Constraint]
    public function small(): bool
    {
        $new = $this->get('_flash.new', []);
        $old = $this->get('_flash.old', []);
        // array_diff() keeps the keys of a list, so its indexes would grow for ever
        return count($new) + count($old) <= 2 && max([0, ...array_keys($new), ...array_keys($old)]) <= 2;
    }

    #[Invariant]
    public function aKeyIsThereExactlyWhenTheModelSaysSo(): bool
    {
        foreach ($this->state as $key => $state) {
            if ($this->has($key) !== in_array($state, ['new', 'old', 'kept'], true)) {
                return false;
            }
        }
        return true;
    }
}
}
