#!/bin/bash
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
# usage: run_matrix.sh CFG [MODULE]  (runs TLA-PHP and TLC on MODULE.tla (default DatabaseLockModel) with CFG.cfg, one summary line each)
c=$1
m=${2:-DatabaseLockModel}
T=$ROOT/bin/tla
JAR=${TLC_JAR:-tla2tools.jar}
cd "$(dirname "$0")"
s=$(date +%s)
a=$(XDEBUG_MODE=off timeout 120 php $T check -deadlock -config $c.cfg $m.tla 2>&1)
e=$(date +%s)
ra=$(echo "$a" | grep -E "Invariant .* is violated|No error has been found|^Error:" | head -1)
sa=$(echo "$a" | grep -E "states generated" | tail -1)
da=$(echo "$a" | grep -E "depth" | tail -1)
META=${TMPDIR:-/tmp}/tla-php-bug-hunt/$(basename "$PWD"); mkdir -p "$META/$c"
b=$(timeout 120 java -XX:+UseSerialGC -cp $JAR tlc2.TLC -noTE -deadlock -metadir "$META/$c" -config $c.cfg $m.tla 2>&1)
e2=$(date +%s)
rb=$(echo "$b" | grep -E "Invariant .* is violated|No error has been found|^Error:" | head -1)
sb=$(echo "$b" | grep -E "states generated" | tail -1)
db=$(echo "$b" | grep -E "depth of the complete state graph" | tail -1)
echo "$c"
echo "  TLA-PHP $((e-s))s: $ra | $sa | $da"
echo "  TLC     $((e2-e))s: $rb | $sb | $db"
