<?php
// What libxml says of a document that is wrong: kept, or as warnings.
set_error_handler(function (int $level, string $message): bool {
    echo "warning {$level}: {$message}\n";
    return true;
});
var_dump(simplexml_load_string("<a>\n<b></a>"));
try {
    new SimpleXMLElement('<a>');
} catch (Exception $error) {
    echo get_class($error), ' ', $error->getMessage(), "\n";
}
var_dump(@simplexml_load_string('<a>'), libxml_get_errors(), libxml_get_last_error()->message);
var_dump(libxml_use_internal_errors(true), libxml_use_internal_errors());
var_dump(simplexml_load_string("<a>\n<b></a>"), simplexml_load_string('<fine/>') instanceof SimpleXMLElement);
foreach (libxml_get_errors() as $error) {
    echo get_class($error), " {$error->level} {$error->code} {$error->line}:{$error->column} ", trim($error->message), "\n";
}
var_dump(libxml_get_last_error()->message);
libxml_clear_errors();
var_dump(libxml_get_errors());
var_dump((new DOMDocument())->loadXML('<a><b></a>'), count(libxml_get_errors()) > 0);
var_dump(libxml_use_internal_errors(false), libxml_get_errors());
