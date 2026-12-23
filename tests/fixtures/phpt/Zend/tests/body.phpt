--TEST--
A body that the program asks for, with a limit of its own, and once only
--SKIPIF--
<?php
if (PHP_VERSION_ID < 80400) {
    die('skip not before 8.4');
}
?>
--ENV--
REQUEST_METHOD=PUT
--POST_RAW--
Content-Type: multipart/form-data; boundary=XX
--XX
Content-Disposition: form-data; name="a[]"

1
--XX
Content-Disposition: form-data; name="f"; filename="one.txt"

first
--XX
Content-Disposition: form-data; name="g"; filename="two.txt"

second
--XX--
--FILE--
<?php
try {
    request_parse_body(['max_file_uploads' => 0, 'max_input_vars' => 0, 'max_multipart_body_parts' => 9]);
} catch (RequestParseBodyException $error) {
    echo $error->getMessage(), "\n", $error->getPrevious()->getMessage(), "\n";
}
echo json_encode([request_parse_body(), file_get_contents('php://input'), $_POST]), "\n";
try {
    request_parse_body(['max_input_vars' => 1.5]);
} catch (ValueError $error) {
    echo $error->getMessage(), "\n";
}
?>
--EXPECT--
Maximum number of allowable file uploads has been exceeded
Input variables exceeded 0. To increase the limit change max_input_vars in php.ini.
[[[],[]],"",[]]
Invalid float value in $options argument
