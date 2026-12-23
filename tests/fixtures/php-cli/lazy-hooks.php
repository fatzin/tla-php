<?php
class A { private array $l { get => $this->l ??= $this->mk(); } private ?string $n { get => $this->n ??= 'n'; } private function mk() { echo "mk "; return [1]; } function go() { var_dump($this->l, $this->n, $this->l, isset($this->l), $this->l[0] ?? 5); } }
(new A)->go();
