<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

#[ORM\Entity]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt')]
class Purchase extends Named
{
    #[ORM\ManyToOne(targetEntity: Customer::class, inversedBy: 'purchases')]
    #[ORM\JoinColumn(nullable: false)]
    public ?Customer $customer = null;

    #[ORM\Column]
    public int $price = 0;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(string $name = '', int $price = 0) { [$this->name, $this->price] = [$name, $price]; }

    /** The class has no #[ORM\HasLifecycleCallbacks] of its own, but the one above does. */
    #[ORM\PostLoad]
    public function loaded(): void { \App\Log::add("callback postLoad {$this->name}"); }
}
