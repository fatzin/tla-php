<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Tag
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 40)]
    public string $name = '';

    public function __construct(string $name = '') { $this->name = $name; }

    /** Never called: the class does not say #[ORM\HasLifecycleCallbacks]. */
    #[ORM\PrePersist]
    public function starting(): void { \App\Log::add("callback prePersist {$this->name}"); }
}
