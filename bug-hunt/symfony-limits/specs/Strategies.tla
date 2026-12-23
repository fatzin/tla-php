---------------------------- MODULE Strategies ----------------------------
(* ConsensusStrategy / UnanimousStrategy (src/Symfony/Component/Lock/Strategy/*.php), over the integers.
   Consistency that CombinedStore relies on (CombinedStore.php:64, :196-201):
   canBeMet(f, n) <=> the best possible outcome, n - f successes, still meets the strategy. *)
EXTENDS Integers
ConsIsMet(s, n)   == 2 * s > n          \* ConsensusStrategy.php:23  $numberOfSuccess > ($numberOfItems / 2)
ConsCanBe(f, n)   == 2 * f < n          \* ConsensusStrategy.php:28  $numberOfFailure < ($numberOfItems / 2)
UnanIsMet(s, n)   == s = n              \* UnanimousStrategy.php:23
UnanCanBe(f, n)   == f = 0              \* UnanimousStrategy.php:28
Ns == 1..9
Consistent(isMet(_, _), canBe(_, _)) ==
  \A n \in Ns : \A f \in 0..n : canBe(f, n) <=> isMet(n - f, n)
\* two quorums intersect: s1 + s2 > n  (needed for mutual exclusion)
Intersect(isMet(_, _)) ==
  \A n \in Ns : \A s1, s2 \in 0..n : (isMet(s1, n) /\ isMet(s2, n)) => s1 + s2 > n
=============================================================================
