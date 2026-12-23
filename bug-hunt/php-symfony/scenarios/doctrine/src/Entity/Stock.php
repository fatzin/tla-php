<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Stock
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Version, ORM\Column(type: 'integer')]
    private int $version = 1;

    public function __construct(#[ORM\Column] private int $left = 1) {}

    public function left(): int { return $this->left; }
    public function take(): void { if ($this->left < 1) { throw new \DomainException('sold out'); } $this->left--; }
}
