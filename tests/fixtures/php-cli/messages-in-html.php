<?php

ini_set('html_errors', '1');
hex2bin("a'<b>");
trigger_error("a'<b>&\"c\"");
ini_set('docref_root', '/manual/');
ini_set('docref_ext', '.htm');
hex2bin("a'<b>");
file("no'such<\"f\">");
echo $missing;
ini_set('date.timezone', "x'<y>");
ini_set('html_errors', '0');
hex2bin('a');
ini_set('html_errors', '1');
throw new Exception("t'<\"u\">&");
