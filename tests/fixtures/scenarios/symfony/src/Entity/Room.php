<?php

namespace App\Entity;

use App\Repository\RoomRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RoomRepository::class)]
#[ORM\Table(name: 'room')]
class Room
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 50, unique: true)]
    private string $name;

    #[ORM\Column]
    private int $freeSeats;

    /** @var Collection<int, Booking> */
    #[ORM\OneToMany(targetEntity: Booking::class, mappedBy: 'room', cascade: ['persist'], orphanRemoval: true)]
    private Collection $bookings;

    public function __construct(string $name, int $freeSeats)
    {
        $this->name = $name;
        $this->freeSeats = $freeSeats;
        $this->bookings = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getFreeSeats(): int
    {
        return $this->freeSeats;
    }

    public function book(string $guest, int $seats): Booking
    {
        if ($seats > $this->freeSeats) {
            throw new \DomainException("Only {$this->freeSeats} seats left");
        }
        $this->freeSeats -= $seats;
        $booking = new Booking($this, $guest, $seats);
        $this->bookings->add($booking);

        return $booking;
    }

    /** @return Collection<int, Booking> */
    public function getBookings(): Collection
    {
        return $this->bookings;
    }

    public function cancel(Booking $booking): void
    {
        if ($this->bookings->removeElement($booking)) {
            $this->freeSeats += $booking->getSeats();
        }
    }
}
