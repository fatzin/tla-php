<?php
namespace App\State;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Slot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
final class BookingProcessor implements ProcessorInterface
{
    public function __construct(#[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')] private ProcessorInterface $persist, private EntityManagerInterface $em, private Security $security) {}
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $slot = $this->em->find(Slot::class, $data->slotId);
        if ($slot->taken >= $slot->capacity) { throw new ConflictHttpException('Full'); }
        $slot->taken++;
        $data->owner = $this->security->getUser();
        return $this->persist->process($data, $operation, $uriVariables, $context);
    }
}
