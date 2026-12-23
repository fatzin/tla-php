<?php

namespace App\Controllers;

use CodeIgniter\RESTful\ResourceController;

/** Makes the protected helpers of the response trait callable, for the checks. */
class Responder extends ResourceController
{
    public function call(string $method, ...$arguments)
    {
        return $this->{$method}(...$arguments);
    }
}
