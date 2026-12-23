#!/bin/bash
# Reproduces every result in report.md.  Runs checks one after the other, each with `timeout 120`.
# Usage: ./reproduce.sh            (all)      ./reproduce.sh filelock   (one directory)
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
H=$ROOT/bug-hunt
T="XDEBUG_MODE=off timeout 120 php $ROOT/bin/tla"
D=$H/laravel-locks
only=${1:-all}
want() { [ "$only" = all ] || [ "$only" = "$1" ]; }

if want arraylock; then cd $D/arraylock
  for f in ArrayLockModel V_expiredLockIsNotLocked V_expiredLockIsOwnedByNobody V_releaseOfExpiredLockFails ArrayLockModelFixed ArrayLockSanity ArrayLockSanity2; do
    echo "== arraylock/$f.php"; eval $T php $f.php 2>&1 | head -12; done; fi
if want memoadd; then cd $D/memoadd
  for f in MemoAdd MemoAddFixed; do echo "== memoadd/$f.php"; eval $T php $f.php 2>&1 | head -14; done; fi
if want dbincrement; then cd $D/dbincrement
  for f in DbIncrement DbIncrementFixed; do echo "== dbincrement/$f.php"; eval $T php $f.php 2>&1 | head -14; done; fi
if want funnel; then cd $D/funnel
  for f in RedisFunnelModel RedisFunnelModelFrom1; do echo "== funnel/$f.php"; eval $T php $f.php 2>&1 | head -10; done; fi
# TLA+ models: run_matrix.sh CFG [MODULE] runs TLA-PHP and then the real TLC on the same cfg and prints one line each.
if want filelock; then cd $D/filelock
  for c in $(ls O*.cfg P4_*.cfg | sed 's/.cfg//'); do ./run_matrix.sh $c FileLockRace; done; fi
if want ratelimiter; then cd $D/ratelimiter
  for c in lost lost_fixed ttl ttl_fixed sanity_put sanity_two; do ./run_matrix.sh $c RateLimiterHit; done; fi
if want flexible; then cd $D/flexible
  for c in orphan_default orphan_ttl exclusive_default exclusive_ttl sanity_refresh sanity_crash; do ./run_matrix.sh $c FlexibleRefresh; done; fi
if want blocktimeout; then cd $D/blocktimeout
  for c in bt bt3 bt_sanity; do ./run_matrix.sh $c BlockTimeout; done; fi
if want availablein; then cd $D/availablein
  for c in redis file sanity; do ./run_matrix.sh $c AvailableIn; done; fi
if want dblock; then cd $D/dblock
  for c in me me4 rel sanity; do ./run_matrix.sh $c DatabaseLockModel; done; ./run_matrix.sh mutant DatabaseLockMutant; fi
