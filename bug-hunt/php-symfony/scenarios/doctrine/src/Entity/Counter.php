<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Same as Stock, but without #[Version]: only locks protect it. */
#[ORM\Entity]
class Counter
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(#[ORM\Column] private int $left = 1) {}

    public function left(): int { return $this->left; }
    public function take(): void { if ($this->left < 1) { throw new \DomainException('sold out'); } $this->left--; }
}
