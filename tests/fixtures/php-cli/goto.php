<?php
$n = 1;
again:
echo "$n\n";
if (++$n <= 3) goto again;
function find(array $rows, int $what): string
{
    foreach ($rows as $row) {
        switch ($row) {
            case $what: goto found;
            default: echo "not $row\n";
        }
    }
    return 'none';
    found:
    try { goto out; } finally { echo "finally\n"; }
    out:
    return "found $row";
}
echo find([1, 2, 3], 2), ' ', find([1], 5), "\n";
function numbers() { $i = 0; next: yield $i++; if ($i < 3) goto next; }
foreach (numbers() as $i) echo $i, "\n";
goto end;
echo "never\n";
end:
echo "end\n";
