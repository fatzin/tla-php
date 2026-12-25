<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Cat extends Pet
{
    #[ORM\Column]
    public int $lives = 9;
}
