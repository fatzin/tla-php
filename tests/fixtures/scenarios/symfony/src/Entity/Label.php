<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Label
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToMany(targetEntity: Article::class, mappedBy: 'labels')]
    private Collection $articles;

    public function __construct(#[ORM\Column] private string $name)
    {
        $this->articles = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getArticles(): Collection { return $this->articles; }
}
