<?php
// ArrayAdapter::save() reads the protected properties of a CacheItem with (array).
final class Holder { protected int $secret = 1; }
final class ObjectCast
{
    private int $n = 0;
    public function read(): void { $a = (array) new Holder(); $this->n = $a["\0*\0secret"]; }
}
