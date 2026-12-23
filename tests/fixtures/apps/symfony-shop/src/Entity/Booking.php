<?php
namespace App\Entity;
use ApiPlatform\Metadata\GetCollection;
use Symfony\Component\Validator\Constraints as Assert;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use App\State\BookingProcessor;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]
#[ApiResource(operations: [new Get(), new GetCollection(), new Post(processor: BookingProcessor::class, security: "is_granted('ROLE_USER')")])]
class Booking
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null;
    #[ORM\Column, Assert\Positive] public int $slotId = 0;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] public ?User $owner = null;
}
