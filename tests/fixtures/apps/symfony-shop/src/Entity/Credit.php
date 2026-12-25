<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Credit extends Invoice
{
    #[ORM\Column(name: 'given_back')]
    public int $amount = 1;
}
