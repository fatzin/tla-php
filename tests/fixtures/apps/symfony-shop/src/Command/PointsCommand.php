<?php
namespace App\Command;
use App\Entity\User; use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument; use Symfony\Component\Console\Attribute\AsCommand; use Symfony\Component\Console\Attribute\Option; use Symfony\Component\Console\Command\Command; use Symfony\Component\Console\Style\SymfonyStyle;
#[AsCommand('app:points', 'Gives points')] final class PointsCommand
{
    public function __construct(private EntityManagerInterface $em) {}
    public function __invoke(SymfonyStyle $io, #[Argument('Who')] string $email, #[Argument('How many')] int $amount = 5, #[Option('Twice')] bool $double = false): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($user === null) { $io->error("Nobody is called {$email}"); return Command::FAILURE; }
        $user->points += $double ? 2 * $amount : $amount; $this->em->flush();
        $io->table(['Who', 'Points'], [[$user->email, $user->points]]); $io->success('Done');
        return Command::SUCCESS;
    }
}
