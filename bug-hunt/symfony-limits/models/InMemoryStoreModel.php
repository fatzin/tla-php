<?php

declare(strict_types=1);

namespace Hunt;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Range;

/**
 * Reduction of Symfony\Component\Lock\Store\InMemoryStore (Component/Lock/Store/InMemoryStore.php, "IM:").
 *
 * Reduction: one resource, so $hashKey is the constant 1; a Key object is its token (1..3, getUniqueToken()
 * at IM:117-125 makes one random token per Key); LockConflictedException -> \RuntimeException.
 * Everything else keeps the original branches, in the original order.
 * The ghost $violation records breaches of the contract of the store:
 *   - an exclusive holder is alone, a shared holder never coexists with an exclusive one
 *   - save() succeeds iff nobody else holds the resource (promotion included)
 *   - saveRead() succeeds iff nobody else holds it exclusively (demotion included)
 *   - exists() says true exactly for the tokens that acquired and did not release
 */
final class InMemoryStoreModel
{
    /** @var array<int, int> */
    private array $locks = [];                 // IM:26
    /** @var array<int, array<int, bool>> */
    private array $readLocks = [];             // IM:27

    private int $violation = 0;
    /** @var array<int, bool> */
    private array $holds = [];                 // ghost: what each Key believes after the last successful call

    /** @param int<1, 3> $t */
    public function save(int $t): void
    {
        $others = $this->othersHold($t, true);
        if (!$this->doSave($t)) {              // reduction: "throw LockConflictedException" -> "return false"
            if (!$others) {
                $this->violation = 2;          // spurious conflict
            }
            throw new \RuntimeException('conflict');
        }
        if ($others) {
            $this->violation = 3;              // exclusive lock granted while someone else holds
        }
        $this->holds[$t] = true;
    }

    /** @param int<1, 3> $t */
    public function saveRead(int $t): void
    {
        $others = $this->othersHold($t, false);
        if (!$this->doSaveRead($t)) {
            if (!$others) {
                $this->violation = 4;          // spurious conflict
            }
            throw new \RuntimeException('conflict');
        }
        if ($others) {
            $this->violation = 5;              // shared lock granted next to an exclusive holder
        }
        $this->holds[$t] = true;
    }

    /** @param int<1, 3> $t */
    public function delete(int $t): void
    {
        // IM:88 if (!$key->hasState(__CLASS__)) return;  -> a Key without token: modelled by "never used" = not in $holds and not stored
        $hashKey = 1;
        unset($this->readLocks[$hashKey][$t]);                       // IM:95
        if (\count($this->readLocks[$hashKey] ?? []) === 0) {          // IM:96 (reduction: !array -> count() === 0)
            unset($this->readLocks[$hashKey]);
        }
        if (($this->locks[$hashKey] ?? null) === $t) {               // IM:100
            unset($this->locks[$hashKey]);
        }
        $this->holds[$t] = false;
    }

    private function doSave(int $token): bool
    {
        $hashKey = 1;
        if (isset($this->locks[$hashKey])) {                          // IM:33
            if ($this->locks[$hashKey] === $token) {                  // IM:35
                return true;
            }
            return false;                                             // IM:39 throw LockConflictedException
        }
        if (isset($this->readLocks[$hashKey][$token]) && 1 === \count($this->readLocks[$hashKey])) {   // IM:43
            unset($this->readLocks[$hashKey]);
            $this->locks[$hashKey] = $token;
            return true;
        }
        if (\count($this->readLocks[$hashKey] ?? []) > 0) {           // IM:50 (reduction: truthiness of an array -> count() > 0)
            return false;                                             // IM:51
        }
        $this->locks[$hashKey] = $token;                              // IM:54
        return true;
    }

    private function doSaveRead(int $token): bool
    {
        $hashKey = 1;
        if (isset($this->readLocks[$hashKey])) {                      // IM:63
            $this->readLocks[$hashKey][$token] = true;
            return true;
        }
        if (isset($this->locks[$hashKey])) {                          // IM:70
            if ($this->locks[$hashKey] !== $token) {
                return false;                                         // IM:72
            }
            unset($this->locks[$hashKey]);                            // IM:75
        }
        $this->readLocks[$hashKey][$token] = true;                    // IM:78
        return true;
    }

    // IM:105-115 exists() for the Key of token $t
    /** @param int<1, 3> $t */
    public function exists(int $t): bool
    {
        $hashKey = 1;
        return isset($this->readLocks[$hashKey][$t]) || ($this->locks[$hashKey] ?? null) === $t;
    }

    // does a token other than $t hold the resource (any mode if $exclusive, else only exclusively)?
    private function othersHold(int $t, bool $exclusive): bool
    {
        $hashKey = 1;
        if (isset($this->locks[$hashKey]) && $this->locks[$hashKey] !== $t) {
            return true;
        }
        if ($exclusive) {
            foreach ([1, 2, 3] as $o) {
                if ($o !== $t && isset($this->readLocks[$hashKey][$o])) {
                    return true;
                }
            }
        }
        return false;
    }

    #[Invariant]
    public function exclusiveHolderIsAlone(): bool
    {
        $hashKey = 1;
        return !isset($this->locks[$hashKey]) || !isset($this->readLocks[$hashKey]);
    }

    #[Invariant]
    public function noViolation(): bool
    {
        return $this->violation === 0;
    }

    #[Invariant]
    public function existsMatchesHolding(): bool
    {
        foreach ([1, 2, 3] as $t) {
            if ($this->exists($t) !== ($this->holds[$t] ?? false)) {
                return false;
            }
        }
        return true;
    }
}
