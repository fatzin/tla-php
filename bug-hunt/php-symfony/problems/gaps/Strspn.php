<?php
// ResponseHeaderBag::getCacheControlHeader() uses strspn().
final class Strspn
{
    private int $n = 0;
    public function count(): void { $this->n = strspn('abc', 'ab'); }
}
