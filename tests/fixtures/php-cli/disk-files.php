<?php
// Files, directories, links and permissions in a directory of its own.
umask(022);
$d = sys_get_temp_dir() . '/tla-php-fixture-' . getmypid();
$say = static fn (string $text) => str_replace($d, 'D', $text);
set_error_handler(static function (int $level, string $message) use ($say): bool {
    echo $level === E_NOTICE ? 'Notice: ' : 'Warning: ', $say($message), "\n";
    return true;
});
var_dump(mkdir("{$d}/a/b", 0777, true), mkdir($d), is_dir("{$d}/a/../a/b/."), rmdir("{$d}/a"), file_exists("{$d}/none/../a"));
var_dump(file_put_contents("{$d}/f.txt", ['one', "\n", 'two']), file_put_contents("{$d}/f.txt", "\nthree", FILE_APPEND | LOCK_EX), filesize("{$d}/f.txt"), file("{$d}/f.txt", FILE_IGNORE_NEW_LINES));
var_dump(touch("{$d}/f.txt", 1000, 2000), filemtime("{$d}/f.txt"), fileatime("{$d}/f.txt"), chmod("{$d}/f.txt", 0640), decoct(fileperms("{$d}/f.txt")), count(stat("{$d}/f.txt")), md5_file("{$d}/f.txt"));
var_dump(file_get_contents("{$d}/none"), unlink("{$d}/none"), rmdir("{$d}/f.txt"), opendir("{$d}/f.txt"), scandir("{$d}/none"), file_get_contents("{$d}/f.txt/x"), fopen("{$d}/f.txt", 'x'), fopen("{$d}/f.txt", 'q'), copy("{$d}/none", "{$d}/x"));

// Links
var_dump(symlink("{$d}/f.txt", "{$d}/l1"), symlink('f.txt', "{$d}/l2"), symlink('a', "{$d}/l3"), symlink('none', "{$d}/l4"), symlink('l5', "{$d}/l5"), link("{$d}/f.txt", "{$d}/h"));
foreach (['l1', 'l2', 'l3', 'l4', 'l5', 'h'] as $name) {
    echo $name, ' ', $say(is_link("{$d}/{$name}") ? readlink("{$d}/{$name}") : '-'), ' ', filetype("{$d}/{$name}"), ' ', var_export(file_exists("{$d}/{$name}"), true), ' ', $say((string) realpath("{$d}/{$name}")), "\n";
}
var_dump(stat("{$d}/h")['nlink'], fileinode("{$d}/h") === fileinode("{$d}/l1"), file_put_contents("{$d}/l4", 'made'), file_get_contents("{$d}/none"), readlink("{$d}/f.txt"));
var_dump(rename("{$d}/l2", "{$d}/a/l2"), file_exists("{$d}/a/l2"), rename("{$d}/f.txt", "{$d}/a"), rename("{$d}/a", "{$d}/c"), array_map($say, glob("{$d}/*")), array_map($say, glob("{$d}/{c,l}*", GLOB_BRACE | GLOB_MARK)), glob("{$d}/z*"));
var_dump(unlink("{$d}/l3"), is_dir("{$d}/c"));

// Directories
$handle = opendir($d);
$names = [];
while (($name = readdir($handle)) !== false) {
    $names[] = $name;
}
sort($names);
echo implode(' ', $names), "\n";
rewinddir($handle);
var_dump(is_string(readdir($handle)), closedir($handle));
$before = getcwd();
var_dump(chdir("{$d}/c"), $say(getcwd()), file_exists('b'), file_put_contents('../here', 'x'), scandir('..', SCANDIR_SORT_DESCENDING), chdir('nowhere'), chdir($before));
$made = tempnam($d, 'pre');
var_dump(str_starts_with($made, "{$d}/pre"), filesize($made), decoct(fileperms($made) & 0777), unlink($made));
try {
    file_get_contents("a\0b");
} catch (ValueError $error) {
    echo $error->getMessage(), "\n";
}
var_dump(file_exists("a\0b"));

// Removes all of it
$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (array_diff(scandir($path), ['.', '..']) as $name) {
        $remove("{$path}/{$name}");
    }
    rmdir($path);
};
$remove($d);
var_dump(file_exists($d));

try {
    link("a\0b", 'c');
} catch (ValueError $error) {
    echo $error->getMessage(), "\n";
}
