<?php

namespace Scenarios;

use Illuminate\Support\Facades\Storage;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too, on a local disk; what it answers there is in answers/StorageChecks.json.

#[Scenario]
final class StorageBasics
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['put and get'] = [Storage::put('a.txt', 'hello'), Storage::get('a.txt')];
        $r['put over'] = [Storage::put('a.txt', 'again'), Storage::get('a.txt')];
        $r['get of a file that is not there'] = Storage::get('nothing.txt');
        $r['exists'] = [Storage::exists('a.txt'), Storage::exists('nothing.txt'), Storage::missing('nothing.txt'), Storage::fileExists('a.txt')];
        $r['a path with directories'] = [Storage::put('docs/2026/b.txt', 'b'), Storage::exists('docs/2026/b.txt'), Storage::exists('docs'), Storage::fileExists('docs'), Storage::directoryExists('docs/2026')];
        $r['a path is normal'] = [Storage::put('/docs//c.txt', 'c'), Storage::get('docs/c.txt')];
        $r['size'] = Storage::size('a.txt');
        $r['move'] = [Storage::move('a.txt', 'moved.txt'), Storage::exists('a.txt'), Storage::get('moved.txt')];
        $r['move of a file that is not there'] = Storage::move('nothing.txt', 'x.txt');
        $r['move over a file'] = (function () { Storage::put('x', '1'); Storage::put('y', '2'); return [Storage::move('x', 'y'), Storage::get('y'), Storage::exists('x')]; })();
        $r['copy'] = [Storage::copy('moved.txt', 'copy.txt'), Storage::get('copy.txt'), Storage::exists('moved.txt')];
        $r['copy of a file that is not there'] = Storage::copy('nothing.txt', 'z.txt');
        $r['delete'] = [Storage::delete('copy.txt'), Storage::exists('copy.txt'), Storage::delete('copy.txt'), Storage::delete(['moved.txt', 'y'])];
        $r['append'] = [Storage::append('log.txt', 'one'), Storage::append('log.txt', 'two'), Storage::get('log.txt')];
        $r['prepend'] = [Storage::prepend('log.txt', 'zero'), Storage::get('log.txt')];
        $r['append with a separator'] = [Storage::append('csv.txt', 'a', ','), Storage::append('csv.txt', 'b', ','), Storage::get('csv.txt')];
        $r['numbers are stored as text'] = [Storage::put('n', 12), Storage::get('n')];
        $r['empty contents'] = [Storage::put('empty', ''), Storage::get('empty'), Storage::exists('empty'), Storage::size('empty')];
        H::answer($r);
    }
}

#[Scenario]
final class StorageListings
{
    #[Process]
    public function run(): void
    {
        foreach (['top.txt', 'docs/a.txt', 'docs/b.txt', 'docs/2026/c.txt', 'docs/2026/q1/d.txt', 'other/e.txt'] as $path) {
            Storage::put($path, $path);
        }
        $r = [];
        $r['files of the root'] = Storage::files();
        $r['files of a directory'] = Storage::files('docs');
        $r['all files'] = Storage::allFiles();
        $r['all files of a directory'] = Storage::allFiles('docs');
        $r['directories of the root'] = Storage::directories();
        $r['directories of docs'] = Storage::directories('docs');
        $r['all directories'] = Storage::allDirectories();
        $r['files of a directory that is not there'] = Storage::files('nothing');
        $r['delete a directory'] = [Storage::deleteDirectory('docs/2026'), Storage::allFiles('docs'), Storage::exists('docs/2026')];
        $r['an empty directory is gone'] = [Storage::deleteDirectory('other'), Storage::directoryExists('other'), Storage::directories()];
        H::answer($r);
    }
}

#[Scenario]
final class StorageDisks
{
    #[Process]
    public function run(): void
    {
        $r = [];
        $r['two disks'] = [Storage::disk('local')->put('f', 'private'), Storage::disk('public')->put('f', 'public'), Storage::disk('local')->get('f'), Storage::disk('public')->get('f'), Storage::get('f')];
        $r['the default disk'] = [Storage::exists('f'), Storage::disk('public')->exists('f')];
        $r['a disk of its own is empty'] = Storage::disk('public')->allFiles();
        $r['url'] = Storage::disk('public')->url('images/a.png');
        $r['fake empties the disk'] = (function () { Storage::fake('public'); return [Storage::disk('public')->exists('f'), Storage::disk('local')->exists('f')]; })();
        H::answer($r);
    }
}
