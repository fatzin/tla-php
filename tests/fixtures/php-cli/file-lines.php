<?php
// What an object of a file gives at its end and between its lines, which PHP 8.6 changed.
$plain = sys_get_temp_dir() . '/sr' . getmypid();
class G extends SplFileObject { public $n = 0; function getCurrentLine(): string { $this->n++; return 'G' . parent::getCurrentLine(); } }
class H extends SplFileObject { public $n = 0; function getCurrentLine(): string { return 'H' . ++$this->n; } }
$do = function (string $label, callable $call) { try { echo $label, '=', json_encode($call()), ' '; } catch (Throwable $e) { echo $label, '!', $e::class, ':', preg_replace('~/tmp/s\w+~', 'F', $e->getMessage()), ' '; } };
foreach (["a\nb\nc\n", "a\n\nb", '', "1 x\n\n2 y\n"] as $n => $text) foreach ([0, 2, 6, 1, 7, 15] as $f) foreach (['SplFileObject', 'G', 'H'] as $c) {
    file_put_contents($plain, $text); $t = new $c($plain); @$t->setCsvControl(',', '"', ''); $t->setFlags($f); echo "== $n $c $f\n";
    foreach (['current', 'fgets', 'getCurrentLine', '__toString', 'fscanf', 'fgetc', 'fgetcsv', 'next'] as $first) {
        $t->rewind(); echo "\n $first: ";
        for ($i = 0; $i < 2; $i++) $do($first, fn () => $first === 'fscanf' ? $t->fscanf('%s') : @$t->$first());
        $do('key', fn () => $t->key()); $do('fgets', fn () => $t->fgets()); $do('key', fn () => $t->key()); $do('current', fn () => $t->current()); $do('key', fn () => $t->key()); $do('valid', fn () => $t->valid());
        $do('gcl', fn () => $t->getCurrentLine()); $do('key', fn () => $t->key()); $do('fscanf', fn () => $t->fscanf('%s %s')); $do('key', fn () => $t->key());
        $do('fgets', fn () => $t->fgets()); $do('gcl', fn () => $t->getCurrentLine()); $do('fscanf', fn () => $t->fscanf('%s')); $do('str', fn () => (string) $t); $do('fgetc', fn () => $t->fgetc()); $do('key', fn () => $t->key()); $do('next', fn () => $t->next()); $do('key', fn () => $t->key());
    }
    $t->rewind(); $i = 0; echo "\n each: "; foreach ($t as $k => $v) { echo $k, json_encode($v), ' '; if (++$i > 6) break; } echo $t->key(), "\n";
    $t->setMaxLineLen(1); $t->rewind(); $i = 0; echo " short: "; foreach ($t as $k => $v) { echo $k, json_encode($v), ' '; if (++$i > 6) break; } echo $t->key(), "\n"; $t->setMaxLineLen(0);
    $t->rewind(); $t->fseek(0, SEEK_END); $do('current', fn () => $t->current()); $do('key', fn () => $t->key()); $do('valid', fn () => $t->valid()); $t->rewind(); $t->current(); $t->fseek(2); $do('fgets', fn () => $t->fgets()); $do('key', fn () => $t->key()); echo "\n";
}
unlink($plain);
