#!/bin/bash
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
# usage: matrix.sh [FixBatch=TRUE|FALSE] [FixRelay=TRUE|FALSE]
# runs every Mode x OnlyInQueue x invariant with TLA-PHP, one run at a time
T=$ROOT/bin/tla
cd "$(dirname "$0")"
mkdir -p out cfg
FB=${1:-FALSE}; FR=${2:-FALSE}
for m in direct batch outbox; do for o in FALSE TRUE; do for inv in NoLeakedLock NoDuplicateInFlight NoSilentLoss; do
  n=${m}_${o}_${inv}_fb${FB}_fr${FR}
  cat > cfg/$n.cfg <<CFG
SPECIFICATION Spec
CONSTANTS MaxDispatch = 3
          Mode = "$m"
          OnlyInQueue = $o
          MaxRetry = 1
          FixBatch = $FB
          FixRelay = $FR
INVARIANTS TypeOK $inv
CFG
  XDEBUG_MODE=off timeout 120 php $T check -deadlock -config cfg/$n.cfg DedupFlows.tla > out/$n.txt 2>&1
  r=$(grep -m1 "^Error: Invariant\|No error has been found" out/$n.txt | sed 's/Model checking completed. //')
  steps=$(grep -c "^State [0-9]*:" out/$n.txt)
  printf "%-8s onlyInQueue=%-5s %-20s %s (trace states: %s)\n" $m $o $inv "$r" $steps
done; done; done
