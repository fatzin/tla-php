<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
class Purchase
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null;
    #[ORM\Column] public string $email = '';
    #[ORM\Column] public int $amount = 0;
    #[ORM\Column] public string $status = 'new';
    #[ORM\Column(nullable: true)] public ?string $rate = null;
}
