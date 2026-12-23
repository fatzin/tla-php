#!/bin/sh
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
# Reproduces every result of report.md.  Nothing here executes the framework: only the reductions in models/ and specs/.
# Usage: sh run-all.sh quick   (PHP reductions and small specs, about 1 minute)
#        sh run-all.sh full    (adds the large specs, about 6 minutes; one check at a time)
D=$(cd "$(dirname "$0")" && pwd)
TLA="php $ROOT/bin/tla"
TLC="java -XX:+UseSerialGC -cp ${TLC_JAR:-tla2tools.jar} tlc2.TLC -noTE -metadir ${TMPDIR:-/tmp}/tla-php-bug-hunt/limits"
export XDEBUG_MODE=off
cd "$D/models" || exit 1
for m in TokenBucketModel FixedWindowModel SlidingWindowModel InMemoryStoreModel CompoundLimiterModel; do
  echo "== tla php $m.php"; timeout 120 $TLA php $m.php 2>&1 | grep -E "^(No error|Invariant violated)|distinct states"
done
cd "$D/specs" || exit 1
echo "== Strategies (tla eval)"; for e in 'Consistent(ConsIsMet, ConsCanBe)' 'Consistent(UnanIsMet, UnanCanBe)' 'Intersect(ConsIsMet)' 'Intersect(UnanIsMet)'; do timeout 60 $TLA eval Strategies.tla "$e"; done
echo "== FlockStore, 2 processes";                   timeout 120 $TLA check FlockStore.tla 2>&1 | grep -E "^Error|states generated|completed"
echo "== FlockStore mutant without the inode check"; timeout 120 $TLA check FlockStore.tla -config FlockStore_nocheck.cfg 2>&1 | grep -E "^Error: Inv|states generated"
echo "== RedisLock, code as it is (violation)";      timeout 120 $TLA check RedisLock.tla 2>&1 | grep -E "^Error: Inv|states generated"
echo "== SemaphoreRedis, code as it is (violation)"; timeout 120 $TLA check SemaphoreRedis.tla -config SemaphoreRedis_FALSE.cfg 2>&1 | grep -E "^Error: Inv|states generated"
echo "== SemaphoreRedis, lifetime before save";      timeout 120 $TLA check SemaphoreRedis.tla -config SemaphoreRedis_TRUE.cfg 2>&1 | grep -E "^Error|states generated|completed"
echo "== CombinedStore unanimous, store faults";     timeout 120 $TLA check CombinedStore.tla -config CombinedStore_unanimous_2_TRUE.cfg -workers 2 2>&1 | grep -E "^Error|states generated|completed"
if [ "$1" = full ]; then
  echo "== FlockStore, 3 processes (35 s)";           timeout 120 $TLA check FlockStore.tla -config FlockStore_p3.cfg -workers 2 2>&1 | grep -E "^Error|states generated|completed"
  echo "== RedisLock with RestoreOnFail (TLA-PHP, 2 workers)"; timeout 120 $TLA check RedisLock.tla -config RedisLock_fixed.cfg -workers 2 2>&1 | grep -E "^Error|states generated|completed"
  echo "== CombinedStore consensus, 3 stores, no faults (TLA-PHP)"; timeout 120 $TLA check CombinedStore.tla -config CombinedStore_consensus_3_FALSE.cfg -workers 2 2>&1 | grep -E "^Error|states generated|completed"
  echo "== CombinedStore consensus, 3 stores, store faults (real TLC)"; timeout 120 $TLC -workers 2 -config CombinedStore_consensus_3_TRUE.cfg CombinedStore.tla 2>&1 | grep -E "^Error|states generated|completed"
fi
