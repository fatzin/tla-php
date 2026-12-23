#!/bin/sh
# Runs the tests of each file in a process of its own, as many at a time as there are cores, or as the argument says.
#
#   scripts/test-in-parts.sh [processes]
#
# It prints the files that fail, with what PHPUnit says of them, and ends with 1 when there are any.
cd "$(dirname "$0")/.." || exit 1
find tests -name '*Test.php' -not -path '*/fixtures/*' -print0 | sort -z | xargs -0 -P "${1:-$(getconf _NPROCESSORS_ONLN)}" -n 1 sh -c '
    start=$(date +%s)
    said=$("${PHP:-php}" vendor/bin/phpunit --do-not-cache-result --colors=never "$1" 2>&1)
    status=$?
    if [ $status -ne 0 ]; then
        printf "%s\n" "== $1 failed" "$said"
        exit 1
    fi
    printf "%s\n" "$1: $(printf "%s" "$said" | grep -E "^(OK|Tests:)" | tail -1) in $(($(date +%s) - start)) s"
' part || exit 1
