<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;
#[ORM\Entity, ORM\Table(name: 'users')]
class User implements UserInterface, \Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column] public ?int $id = null;
    #[ORM\Column(unique: true)] public string $email = '';
    #[ORM\Column] public int $points = 0;
    #[ORM\Column(nullable: true)] public ?string $password = null;
    public function getPassword(): ?string { return $this->password; }
    public function getRoles(): array { return ['ROLE_USER']; }
    public function eraseCredentials(): void {}
    public function getUserIdentifier(): string { return $this->email; }
}
