<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** What the entities of this fixture have in common. */
#[ORM\MappedSuperclass]
#[ORM\HasLifecycleCallbacks]
abstract class Named
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 40)]
    public string $name = '';

    #[ORM\PreFlush]
    public function countFlush(): void { \App\Log::add('callback preFlush ' . $this->name); }
}
