<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\EntityListeners([\App\Listener\OfCustomer::class])]
class Customer extends Named
{
    #[ORM\Column(enumType: Kind::class)]
    public Kind $kind = Kind::Plain;

    #[ORM\Column]
    public int $balance = 0;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $since = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    public ?\DateTime $until = null;

    #[ORM\Column(nullable: true)]
    #[Gedmo\Timestampable(on: 'update')]
    public ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(nullable: true)]
    #[Gedmo\Timestampable(on: 'change', field: 'kind', value: 'gold')]
    public ?\DateTimeImmutable $goldAt = null;

    /** @var Collection<int, Purchase> */
    #[ORM\OneToMany(targetEntity: Purchase::class, mappedBy: 'customer', cascade: ['persist'], orphanRemoval: true)]
    public Collection $purchases;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    public Collection $tags;

    #[ORM\ManyToOne(targetEntity: self::class)]
    public ?Customer $friend = null;

    #[ORM\Version, ORM\Column(type: 'integer')]
    public int $version = 1;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->purchases = new ArrayCollection();
        $this->tags = new ArrayCollection();
    }

    public function buy(string $what, int $price): Purchase
    {
        $purchase = new Purchase($what, $price);
        $purchase->customer = $this;
        $this->purchases->add($purchase);
        return $purchase;
    }

    #[ORM\PrePersist]
    public function starting(): void { \App\Log::add("callback prePersist {$this->name}"); }

    #[ORM\PreUpdate]
    public function changing(PreUpdateEventArgs $event): void
    {
        \App\Log::add("callback preUpdate {$this->name}", $event->getEntityChangeSet());
        if ($event->hasChangedField('balance') && $event->getNewValue('balance') < 0) {
            $event->setNewValue('balance', 0);
        }
    }

    #[ORM\PostUpdate]
    public function changed(): void { \App\Log::add("callback postUpdate {$this->name} {$this->balance}"); }

    public function __toString(): string { return "customer {$this->name}"; }
}
