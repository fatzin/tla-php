<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** What a listener writes about the others. */
#[ORM\Entity]
class Note
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 100)]
    public string $name = '';

    public function __construct(string $name = '') { $this->name = $name; }
}
