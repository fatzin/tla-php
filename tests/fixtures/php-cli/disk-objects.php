<?php
// The classes of files, and compressed files.
$d = sys_get_temp_dir() . '/tla-php-objects-' . getmypid();
mkdir("{$d}/sub/deep", 0777, true);
file_put_contents("{$d}/a.txt", "one\ntwo,2\n\nthree,3\n");
file_put_contents("{$d}/sub/b.csv", "x;y\n1;2\n");
touch("{$d}/sub/deep/c");
$say = static fn (string $text) => str_replace($d, 'D', $text);

$info = new SplFileInfo("{$d}/a.txt");
var_dump($info->getFilename(), $info->getExtension(), $info->getBasename('.txt'), $say($info->getPath()), $info->getSize(), $info->getType(), $info->isFile(), $info->isLink(), $say((string) $info), $say($info->getPathInfo()->getPathname()));
try {
    (new SplFileInfo("{$d}/none"))->getSize();
} catch (RuntimeException $error) {
    echo $say($error->getMessage()), "\n";
}

$file = $info->openFile('r+');
foreach ($file as $number => $line) {
    echo $number, ':', json_encode($line), "\n";
}
$file->setFlags(SplFileObject::DROP_NEW_LINE | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::READ_CSV);
$file->setCsvControl(',', '"', '');
foreach ($file as $number => $row) {
    echo $number, ':', json_encode($row), "\n";
}
$file->setFlags(0);
$file->seek(3);
var_dump($file->key(), $file->current(), $file->eof(), $file->fseek(0, SEEK_END), $file->fwrite('end'), $file->ftell(), $file->ftruncate(5), $file->fstat()['size'], $file->getMaxLineLen());
$file->rewind();
var_dump($file->fread(100), $file->fputcsv(['a b', 'c"d', ''], escape: ''), $file->flock(LOCK_UN));
unset($file);
try {
    new SplFileObject($d);
} catch (LogicException $error) {
    echo $error->getMessage(), "\n";
}
try {
    new SplFileObject("{$d}/none");
} catch (RuntimeException $error) {
    echo $say($error->getMessage()), "\n";
}
$file = new SplTempFileObject(10);
$file->fwrite("x\ny\n");
var_dump($file->getPathname(), iterator_to_array($file), count(iterator_to_array(new LimitIterator($file, 1, 1))));

$names = [];
foreach (new RecursiveIteratorIterator($inner = new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $path => $one) {
    $names[] = $say($path) . ' ' . $one->getType();
}
sort($names);
print_r($names);
$walk = new RecursiveIteratorIterator($inner);
$names = [];
for ($walk->rewind(); $walk->valid(); $walk->next()) {
    $names[] = $walk->getSubPathname();
}
sort($names);
print_r($names);
$found = new GlobIterator("{$d}/*.txt", FilesystemIterator::KEY_AS_FILENAME | FilesystemIterator::CURRENT_AS_PATHNAME);
var_dump(count($found), array_map($say, iterator_to_array($found)));
$dots = 0;
foreach (new DirectoryIterator($d) as $one) {
    $dots += (int) $one->isDot();
}
var_dump($dots);
try {
    new DirectoryIterator("{$d}/none");
} catch (UnexpectedValueException $error) {
    echo $say($error->getMessage()), "\n";
}
$directory = dir($d);
var_dump($say($directory->path), is_string($directory->read()), $directory->close());

if (extension_loaded('zlib')) {
    $f = gzopen("{$d}/z.gz", 'wb');
    var_dump(gzwrite($f, "line\nnext\n"), gzclose($f), gzfile("{$d}/z.gz"), file_get_contents("compress.zlib://{$d}/z.gz"), bin2hex(substr(file_get_contents("{$d}/z.gz"), 0, 2)));
    $context = deflate_init(ZLIB_ENCODING_RAW);
    var_dump(gzinflate(deflate_add($context, 'ab', ZLIB_NO_FLUSH) . deflate_add($context, 'c', ZLIB_FINISH)));
    unlink("{$d}/z.gz");
}
unlink("{$d}/sub/deep/c");
unlink("{$d}/sub/b.csv");
unlink("{$d}/a.txt");
rmdir("{$d}/sub/deep");
rmdir("{$d}/sub");
rmdir($d);

// Settings that the program makes stricter
$here = __DIR__;
var_dump(ini_set('open_basedir', $here), file_exists(__FILE__), @file_get_contents('/etc/hostname'), ini_set('open_basedir', '/'), ini_get('open_basedir') === $here);
echo str_replace($here, 'HERE', parse_ini_string("a = PHP_OS_FAMILY\n[s]\nb[] = 'x'\nb[] = yes", true)['s']['b'][1]), "\n";
echo file_exists('/') ? '' : "end\n";

// Without its constructor, called by name and by reflection
class NeverMade extends SplFileObject
{
    public function __construct() {}
    public function ask() { return $this->eof(); }
}
$made = new NeverMade();
(new ReflectionMethod('SplFileObject', 'setFlags'))->invoke($made, SplFileObject::DROP_NEW_LINE);
foreach ([[$made, 'eof', null], [new ReflectionMethod('NeverMade', 'ask'), 'invoke', $made], [new ReflectionMethod('SplFileObject', 'ftell'), 'invoke', $made]] as [$object, $method, $argument]) {
    try {
        $argument === null ? $object->$method() : $object->$method($argument);
    } catch (Error $error) {
        echo $error->getMessage(), "\n";
    }
}
