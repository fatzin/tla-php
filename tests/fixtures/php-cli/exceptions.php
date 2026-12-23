<?php

// Messages and codes of exceptions, and one that is made with the wrong type.

class NF extends RuntimeException
{
    protected $message = 'not found';
    protected $code = 404;
}
class NG extends Error
{
    protected $message = 'gone';
    function __construct()
    {
        parent::__construct(code: 3);
    }
}
class NH extends NF
{
    function __construct(string $m = '')
    {
        parent::__construct($m);
    }
}
foreach ([new NF(), new NF(''), new NF('x', 5), new NG(), new NF(code: 9), new NH(), new Exception()] as $e) {
    var_dump($e->getMessage(), $e->getCode());
}
function s($m)
{
    return new Exception($m);
}
var_dump(s('q')->getMessage());
try {
    new Exception(null);
} catch (Error $e) {
    echo $e->getMessage();
}
