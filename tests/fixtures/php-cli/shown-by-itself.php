<?php
$a = []; $a[] = &$a; var_dump(json_encode($a, JSON_PARTIAL_OUTPUT_ON_ERROR), json_last_error_msg());
class D { public $a = 1; public $me; function __debugInfo() { return ['r' => var_export($this, true), 'p' => print_r($this->a, true)]; } }
var_dump(new D); print_r(new D);
class E2 { public $a = 1; function __debugInfo() { return ['me' => $this, 'n' => 1]; } } var_dump(new E2); print_r(new E2);
