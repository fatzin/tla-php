<?php
namespace Scen;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Thing
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\Column]
    private int $n = 0;
}
