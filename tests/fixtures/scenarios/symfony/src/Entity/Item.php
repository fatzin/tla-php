<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Item
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Box $box,
        #[ORM\Column(length: 50, nullable: true)]
        private ?string $name = null,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getBox(): Box { return $this->box; }
}
