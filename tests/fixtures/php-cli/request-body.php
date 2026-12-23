<?php

// The options are looked at before the body, which the command line never has.
foreach ([['foo' => 1], [42 => 1], ['' => 1], ['max_input_vars' => []], ['UPLOAD_max_filesize' => '1GB'], null] as $options) {
    try {
        var_dump(request_parse_body(options: $options));
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}
