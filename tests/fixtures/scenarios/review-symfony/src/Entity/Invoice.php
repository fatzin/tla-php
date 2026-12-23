<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
class Invoice
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] private ?int $id = null;
    #[ORM\Column] private bool $paid = false;
    #[ORM\Column] private int $seats = 1;
    #[ORM\Version, ORM\Column(type: 'integer')] private int $version = 1;
    public function getId(): ?int { return $this->id; }
    public function isPaid(): bool { return $this->paid; }
    public function pay(): void { if ($this->paid) { throw new \LogicException('already paid'); } $this->paid = true; }
    public function seats(): int { return $this->seats; }
    public function take(): void { $this->seats--; }
}
