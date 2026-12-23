#!/bin/bash
# the same 36 runs with the real TLC: verdict and state counts must equal the TLA-PHP ones
J=${TLC_JAR:-tla2tools.jar}
cd "$(dirname "$0")"
diffs=0; total=0
for cfg in cfg/*_fb*_fr*.cfg; do
  n=$(basename $cfg .cfg)
  total=$((total+1))
  a=$(grep "states generated\|^Error: Invariant\|No error" out/$n.txt | sed 's/Model checking completed. //' | tr '\n' ' ')
  META=${TMPDIR:-/tmp}/tla-php-bug-hunt/dedup; mkdir -p "$META/$n"
  b=$(timeout 120 java -XX:+UseSerialGC -cp $J tlc2.TLC -noTE -deadlock -metadir "$META/$n" -config $cfg DedupFlows.tla 2>&1 | grep "states generated\|^Error: Invariant\|No error" | grep -v Progress | sed 's/Model checking completed. //' | tr '\n' ' ')
  if [ "$a" != "$b" ]; then diffs=$((diffs+1)); echo "DIFF $n"; echo "  TLA-PHP: $a"; echo "  TLC:     $b"; fi
done
echo "runs: $total, differences: $diffs"
