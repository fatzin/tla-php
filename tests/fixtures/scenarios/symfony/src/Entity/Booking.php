<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class Booking
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'bookings')]
    #[ORM\JoinColumn(nullable: false)]
    private Room $room;

    #[ORM\Column(length: 100)]
    private string $guest;

    #[ORM\Column]
    private int $seats;

    #[ORM\Column(length: 10, enumType: BookingStatus::class)]
    private BookingStatus $status = BookingStatus::New;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct(Room $room, string $guest, int $seats)
    {
        $this->room = $room;
        $this->guest = $guest;
        $this->seats = $seats;
    }

    #[ORM\PrePersist]
    public function setCreatedAt(): void
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRoom(): Room
    {
        return $this->room;
    }

    public function getGuest(): string
    {
        return $this->guest;
    }

    public function getSeats(): int
    {
        return $this->seats;
    }

    public function getStatus(): BookingStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function markPaid(): void
    {
        $this->status = BookingStatus::Paid;
    }
}
