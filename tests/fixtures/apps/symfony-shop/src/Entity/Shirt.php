<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Shirt
{
    #[ORM\Id, ORM\Column]
    public int $id = 1;

    #[ORM\Column(columnDefinition: "ENUM('small','medium','Extra, large (XL)') NOT NULL")]
    public string $size = 'small';
}
