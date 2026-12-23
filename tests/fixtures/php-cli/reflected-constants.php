<?php

// ReflectionConstant, and what PHP says where there is none yet.

const MINE = [1, 'a' => null]; define('N\Other', 1.5);
foreach (['MINE', 'N\Other', 'PHP_VERSION_ID', 'E_ALL', 'SORT_ASC', 'nope', 'null', 'TRUE', '\MINE'] as $n) {
    try {
        $c = new ReflectionConstant($n);
        echo $c->getName(), '|', $c->getNamespaceName(), '|', $c->getShortName(), '|'; var_dump($c->isDeprecated());
        if ($n !== 'PHP_VERSION_ID') echo $c;
        foreach (['getFileName', 'getExtensionName', 'getAttributes'] as $m) { echo $m, ' '; if (method_exists($c, $m)) { $r = $c->$m(); echo is_string($r) ? basename($r) : var_export($r, true); } echo "\n"; }
        if ($n !== 'PHP_VERSION_ID') var_dump($c);
    } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
