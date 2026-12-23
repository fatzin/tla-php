<?php
namespace App\Controller;
use App\Entity\Slot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
final class SlotController extends AbstractController
{
    #[Route('/ping', methods: ['GET'])] public function ping(): JsonResponse { return $this->json(['ok' => true]); }
    #[Route('/slots/{id}/take', methods: ['POST'])] public function take(int $id, EntityManagerInterface $em, #[CurrentUser] User $user): JsonResponse
    {
        $slot = $em->find(Slot::class, $id) ?? throw $this->createNotFoundException();
        if ($slot->taken >= $slot->capacity) { return $this->json(['error' => 'full'], 409); }
        $slot->taken++; $user->points += 10; $em->flush();
        return $this->json(['taken' => $slot->taken], 201);
    }
}
