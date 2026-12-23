#!/bin/sh
# Runs `tla php` on every check of php-laravel/ and php-symfony/ and prints a line for each:
#   bug-hunt/run-php.sh [part of a path]
# The checks of framework classes need the frameworks beside them (they are read, never run):
#   git clone https://github.com/laravel/framework bug-hunt/frameworks/laravel && git -C bug-hunt/frameworks/laravel checkout 09afe3a
#   git clone https://github.com/symfony/symfony bug-hunt/frameworks/symfony && git -C bug-hunt/frameworks/symfony checkout ceef123b
cd "$(dirname "$0")" || exit 1
output=$(mktemp)
trap 'rm -f "$output"' EXIT
grep -rlE '#\[(Invariant|AtEnd|Eventually)' php-laravel php-symfony --include='*.php' | sort | grep -F -- "${1:-/}" | while read -r file; do
  # A file may hold several checks. An abstract class is none.
  for class in $(awk '/#\[Scenario/ { scenario = 1 } /^(#\[.*\] *)?(final |readonly )*class [A-Za-z]/ { for (i = 1; i <= NF; i++) if ($i == "class") name = $(i + 1); if (first == "") first = name; if (scenario) { print name; found = 1 } scenario = 0 } END { if (!found) print "-" }' "$file"); do
    if [ "$class" = - ]; then set -- "$file"; else set -- "$file" --class "$class"; fi
    XDEBUG_MODE=off timeout 120 ../bin/tla php "$@" > "$output" 2>&1
    status=$?
    printf '%-88s exit %-3s %s\n' "$file $([ "$class" = - ] || echo "$class")" "$status" "$(grep -v 'states looked at' "$output" | head -1 | cut -c1-120)"
  done
done
