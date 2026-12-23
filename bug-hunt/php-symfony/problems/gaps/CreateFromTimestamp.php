<?php
// PHP 8.4: Symfony 8's RateLimiter, Lock and others use it.
final class CreateFromTimestamp
{
    private string $at = '';
    public function stamp(): void { $this->at = \DateTimeImmutable::createFromTimestamp(0)->format('c'); }
}
