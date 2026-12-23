<?php
foreach (['Uri\WhatWg\Url', 'Uri\Rfc3986\Uri', 'Uri\UriException', 'Uri\UriComparisonMode'] as $c) { var_dump(class_exists($c)); }
var_dump(extension_loaded('uri'), interface_exists('Uri\Uri'));
try { Uri\WhatWg\Url::parse('http://a'); echo "ok\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
$e = new Exception('a', 3, new Error('b')); $e->__construct('c'); var_dump($e->getMessage(), $e->getCode(), $e->getPrevious()->getMessage());
