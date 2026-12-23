<?php
// What PHP says of processes before it starts one, and what it knows of the user.
$do = function (string $l, callable $c) { echo "$l: "; try { var_dump($c()); } catch (Throwable $e) { echo $e::class, ': ', $e->getMessage(), "\n"; } };
foreach (['exec', 'system', 'passthru', 'shell_exec', 'escapeshellcmd', 'escapeshellarg'] as $f) { $do($f, fn () => $f("a\0b")); if (!str_starts_with($f, 'esc')) $do($f, fn () => $f('')); }
foreach ([["a\0", 'r'], ['true', 'x'], ['true', 'rw'], ["true", "r\0"]] as $a) $do('popen', fn () => popen(...$a));
$m = fopen('php://memory', 'w+'); $c = fopen('php://memory', 'r'); fclose($c);
foreach ([[[], []], [[''], []], [["a\0b"], []], [['true', "x\0"], []], ['true', ['a' => ['pipe', 'r']]], ['true', [0 => ['pipe']]], ['true', [0 => []]], ['true', [0 => ['nope']]], ['true', [0 => ['nope', 'r']]], ['true', [0 => 'x']], ['true', [0 => 1]], ['true', [0 => ['file']]], ['true', [0 => ['file', '/none/x']]], ['true', [0 => ['redirect']]], ['true', [0 => ['redirect', 7]]], ['true', [0 => ['redirect', 'a']]], ['true', [0 => $m]], ['true', [0 => $c]], ['true', [0 => stream_context_create()]], ['true', [0 => null]], ['true', [0 => [1, 2]]], ['true', [0 => ['file', '/none/x', 'r']]]] as $i => $a) $do("proc_open $i", fn () => is_resource($p = proc_open($a[0], $a[1], $pipes)) ? 'started' : $p);
foreach (['proc_close', 'proc_terminate', 'proc_get_status', 'proc_close'] as $f) { $do($f, fn () => $f($m)); $do($f, fn () => $f($c)); }
$do('posix', fn () => [posix_getuid() === posix_geteuid(), posix_getpwuid(posix_getuid())['uid'] === posix_getuid(), posix_getgrgid(posix_getgid())['name'] !== '', posix_strerror(2), posix_getppid() > 0, count(posix_times()), posix_getpwnam('no such one'), posix_get_last_error(), posix_ctermid(), posix_getrlimit()['soft core'] !== '', posix_uname()['sysname'], function_exists('posix_kill')]);
$do('pclose', fn () => pclose($c));
