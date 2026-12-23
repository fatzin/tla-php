#!/bin/bash
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
f=$1; shift
VARS=${VARS:-"pc|pending|failedCnt|failedIds|finallyCalls|thenCalls|catchCalls"}
XDEBUG_MODE=off timeout 120 php $ROOT/bin/tla check "$f" "$@" 2>&1 | awk -v vars="$VARS" '
/^State/ { if (line) print line; line=$0; next }
/^\/\\ / { s=$0; sub(/^\/\\ /,"",s); n=index(s," = "); k=substr(s,1,n-1); if (k ~ "^(" vars ")$") line = line " | " s; next }
/^(Error|Invariant|[0-9]+ states|The depth|Finished|Model checking|[0-9]+ distinct)/ { if (line) {print line; line=""}; print; next }
END { if (line) print line }'
