<?php
/** firstOrCreate() inside a transaction of MySQL (repeatable read), two real connections. */
$loader = require (getenv('LARAVEL_APP') ?: __DIR__ . '/laravel') . '/vendor/autoload.php';
use Illuminate\Database\Capsule\Manager as DB; use Illuminate\Database\Eloquent\Model;
$db = new DB;
foreach (['default', 'other'] as $name) { $db->addConnection(['driver' => 'mysql', 'host' => getenv('MYSQL_HOST') ?: '127.0.0.1', 'database' => 'test', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4'], $name); }
$db->setAsGlobal(); $db->bootEloquent();
class Page extends Model { public $timestamps = false; protected $guarded = []; }
foreach (['REPEATABLE READ', 'READ COMMITTED'] as $level) {
    DB::schema()->dropIfExists('pages'); DB::schema()->create('pages', function ($t) { $t->id(); $t->string('url')->unique(); $t->integer('visits')->default(0); });
    DB::connection()->statement("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
    try {
        $got = DB::connection()->transaction(function () {
            Page::count(); // any read: the snapshot of the transaction starts here
            DB::connection('other')->table('pages')->insert(['url' => '/', 'visits' => 1]); // another request, committed
            return Page::firstOrCreate(['url' => '/'])->id;
        });
        $result = "row {$got}";
    } catch (Throwable $e) { $result = $e::class; }
    printf("%-16s firstOrCreate(): %s; rows with that url: %d\n", $level, $result, DB::connection('other')->table('pages')->where('url', '/')->count());
}
