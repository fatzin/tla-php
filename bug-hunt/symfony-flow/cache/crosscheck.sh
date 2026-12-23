#!/bin/bash
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
T=$ROOT/bin/tla; J=${TLC_JAR:-tla2tools.jar}
cd "$(dirname "$0")"
while read mod cfg; do
  echo "== $cfg"
  echo -n "TLA-PHP: "; XDEBUG_MODE=off timeout 120 php $T check -deadlock -config $cfg.cfg $mod.tla 2>&1 | grep "states generated\|No error\|^Error: Inv" | tr '\n' ' '; echo
  echo -n "TLC:     "; META=${TMPDIR:-/tmp}/tla-php-bug-hunt/cache; mkdir -p "$META/$cfg"; timeout 120 java -XX:+UseSerialGC -cp $J tlc2.TLC -noTE -deadlock -metadir "$META/$cfg" -config $cfg.cfg $mod.tla 2>&1 | grep "states generated\|No error\|^Error: Inv" | tr '\n' ' '; echo
done <<LIST
TagStale TagStale_TRUE_NoStaleRead
TagStale TagStale_FALSE_NoStaleRead
TagOrphan TagOrphan_FALSE_GTRUE_IndexComplete
TagOrphan TagOrphan_TRUE_GTRUE_IndexComplete
LIST
