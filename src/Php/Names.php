<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * Gives PHP names names that TLA+ accepts. PHP has a namespace each for
 * properties, methods and variables; a TLA+ module has one, and a name in it
 * cannot be declared again in an inner scope.
 */
final class Names
{
    private const array RESERVED = [
        'ASSUME', 'ASSUMPTION', 'AXIOM', 'BY', 'CASE', 'CHOOSE', 'CONSTANT', 'CONSTANTS', 'COROLLARY', 'DEF', 'DEFINE', 'DEFS',
        'DOMAIN', 'ELSE', 'ENABLED', 'EXCEPT', 'EXTENDS', 'HAVE', 'HIDE', 'IF', 'IN', 'INSTANCE', 'LAMBDA', 'LEMMA', 'LET', 'LOCAL',
        'MODULE', 'NEW', 'OBVIOUS', 'OMITTED', 'ONLY', 'OTHER', 'PICK', 'PROOF', 'PROPOSITION', 'PROVE', 'QED', 'RECURSIVE',
        'SF_', 'STATE', 'ACTION', 'TEMPORAL', 'SUBSET', 'SUFFICES', 'TAKE', 'THEN', 'THEOREM', 'UNCHANGED', 'UNION', 'USE',
        'VARIABLE', 'VARIABLES', 'WF_', 'WITH', 'WITNESS', 'TRUE', 'FALSE', 'BOOLEAN', 'STRING',
        'Nat', 'Int', 'Real', 'Seq', 'Len', 'Append', 'Head', 'Tail', 'SubSeq', 'SelectSeq', 'IsFiniteSet', 'Cardinality',
        'Print', 'PrintT', 'Assert', 'JavaTime', 'TLCGet', 'TLCSet', 'Permutations', 'SortSeq', 'RandomElement', 'Any', 'ToString', 'TLCEval',
        // Parameters and local names of the helpers in Tla::HELPERS and of the operators of enum values.
        'f_', 'key_', 'keys_', 'k_', 'a_', 'b_', 'q_', 's_', 'offset_', 'length_', 'first_', 'last_', 'i_', 'case_',
        'Init', 'Next', 'Spec', 'vars', 'null',
    ];

    /** @var array<string, true> */
    private array $global;
    /** @var array<string, true> names bound inside the current definition */
    private array $local = [];

    public function __construct()
    {
        $this->global = array_fill_keys([...self::RESERVED, ...array_keys(Tla::HELPERS)], true);
    }

    /** A name for the whole module. */
    public function addGlobal(string $name): string
    {
        $name = $this->choose($name);
        $this->global[$name] = true;
        return $name;
    }

    /** A name inside the current definition, different from every other there. */
    public function addLocal(string $name): string
    {
        $name = $this->choose($name);
        $this->local[$name] = true;
        return $name;
    }

    public function startDefinition(): void
    {
        $this->local = [];
    }

    /** @return array<string, true> */
    public function save(): array
    {
        return $this->local;
    }

    /** @param array<string, true> $saved */
    public function restore(array $saved): void
    {
        $this->local = $saved;
    }

    private function choose(string $name): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9_]/', '_', $name);
        if (preg_match('/[A-Za-z]/', $name) !== 1 || preg_match('/^(\d|WF_|SF_)/', $name) === 1) {
            $name = "v_{$name}";
        }
        $chosen = $name;
        for ($i = 1; isset($this->global[$chosen]) || isset($this->local[$chosen]); $i++) {
            $chosen = "{$name}_{$i}";
        }
        return $chosen;
    }
}
