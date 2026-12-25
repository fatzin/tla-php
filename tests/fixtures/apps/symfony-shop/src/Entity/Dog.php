<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Dog extends Pet
{
    #[ORM\Column]
    public bool $isLoud = true;
}
