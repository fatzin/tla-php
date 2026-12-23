<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** What Item belongs to, with nothing that cascades. */
#[ORM\Entity]
class Box
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(#[ORM\Column(length: 50, unique: true)] private string $label)
    {
    }

    public function getId(): ?int { return $this->id; }
    public function getLabel(): string { return $this->label; }
    public function setLabel(string $label): void { $this->label = $label; }
}
