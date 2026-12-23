<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\UniqueConstraint(fields: ['title', 'draft'])]
#[ORM\HasLifecycleCallbacks]
class Article extends Timestamped
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Embedded]
    private Price $price;

    #[ORM\Column]
    private bool $draft = true;

    #[ORM\Column]
    private array $meta = [];

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $rating = '0.00';

    #[ORM\Column(type: 'datetime')]
    private \DateTime $seenAt;

    /** @var Collection<int, Label> */
    #[ORM\ManyToMany(targetEntity: Label::class, inversedBy: 'articles', cascade: ['persist'])]
    private Collection $labels;

    #[ORM\ManyToOne]
    private ?Room $room = null;

    public function __construct(#[ORM\Column] private string $title, Price $price)
    {
        $this->id = Uuid::v7();
        $this->price = $price;
        $this->labels = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable('2025-05-05');
        $this->seenAt = new \DateTime('2025-05-05');
    }

    #[ORM\PreUpdate]
    public function onUpdate(): void
    {
        $this->touch();
    }

    public function getId(): Uuid { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): void { $this->title = $title; }
    public function getPrice(): Price { return $this->price; }
    public function setPrice(Price $price): void { $this->price = $price; }
    public function isDraft(): bool { return $this->draft; }
    public function publish(): void { $this->draft = false; }
    public function getMeta(): array { return $this->meta; }
    public function setMeta(array $meta): void { $this->meta = $meta; }
    public function getSeenAt(): \DateTime { return $this->seenAt; }
    public function getLabels(): Collection { return $this->labels; }
    public function getRoom(): ?Room { return $this->room; }
    public function setRoom(?Room $room): void { $this->room = $room; }
}
