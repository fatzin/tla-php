<?php

namespace App\Entity;

use App\Service\Level;
use Doctrine\ORM\Mapping as ORM;
use TlaPhp\Php\Model;

/** Versioned, and it says what happens to it, and inside which transaction. */
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class Account
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    public function __construct(
        #[ORM\Column(length: 50, unique: true)]
        private string $name,
        #[ORM\Column]
        private int $balance,
    ) {
    }

    private function said(string $event): void
    {
        Model::record('events', "{$event} {$this->name} level " . Level::$db->getTransactionNestingLevel());
    }

    #[ORM\PrePersist]
    public function prePersist(): void { $this->said('PrePersist'); }
    #[ORM\PostPersist]
    public function postPersist(): void { $this->said('PostPersist'); }
    #[ORM\PreUpdate]
    public function preUpdate(): void { $this->said('PreUpdate'); }
    #[ORM\PostUpdate]
    public function postUpdate(): void { $this->said('PostUpdate'); }
    #[ORM\PreRemove]
    public function preRemove(): void { $this->said('PreRemove'); }
    #[ORM\PostRemove]
    public function postRemove(): void { $this->said('PostRemove'); }
    #[ORM\PostLoad]
    public function postLoad(): void { $this->said('PostLoad'); }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getBalance(): int { return $this->balance; }
    public function setBalance(int $balance): void { $this->balance = $balance; }
    public function getVersion(): int { return $this->version; }
}
