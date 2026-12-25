<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Invoice extends Document
{
    #[ORM\Column]
    public int $total = 3;
    #[ORM\ManyToOne, ORM\JoinColumn(name: 'paid_by', nullable: false)]
    public Pet $payer;
}
