<?php

// The settings of php.ini, and what they change.

var_dump(ini_get('precision'), ini_get('no_such_setting'), ini_set('no_such_setting', '1'));
var_dump(ini_set('precision', '5'), 1 / 3, (string) (1 / 3));
echo 1 / 3, "\n";
ini_set('serialize_precision', '4');
var_dump(1 / 3);
echo json_encode(1 / 3), ' ', serialize(0.1234567), "\n";
var_export(1 / 3);
echo "\n";
ini_restore('precision');
ini_restore('serialize_precision');
var_dump(ini_get('precision'), 1 / 3);

foreach (['1K', '2M', '1G', '-1', '0x10', '10X', ''] as $size) {
    var_dump(ini_parse_quantity($size));
}

var_dump(ini_set('arg_separator.output', ';'), http_build_query(['a' => 1, 'b' => 2]));
ini_restore('arg_separator.output');

echo $undefined;
ini_set('error_prepend_string', '<<');
ini_set('error_append_string', ">>\n");
echo $undefined;
ini_set('error_prepend_string', '');
ini_set('error_append_string', '');
ini_set('html_errors', '1');
echo $undefined;
ini_set('html_errors', '0');
ini_set('display_errors', '0');
echo $undefined;
echo error_get_last()['message'], "\n";
ini_set('display_errors', '1');
error_reporting(E_ALL);
var_dump(error_reporting(E_ERROR) === E_ALL, ini_get('error_reporting'));
echo $undefined;
ini_set('error_reporting', (string) E_ALL);
var_dump(error_reporting() === E_ALL);
ini_set('ignore_repeated_errors', '1');
for ($i = 0; $i < 3; $i++) {
    echo $undefined;
}

$all = ini_get_all('pcre', false);
var_dump(isset($all['pcre.backtrack_limit']), ini_get_all('pcre')['pcre.backtrack_limit']['access']);
