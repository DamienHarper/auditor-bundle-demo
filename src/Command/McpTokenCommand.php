<?php

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives a user a new token of the MCP endpoint (/audit/mcp) and prints it once: only its SHA-256 is stored, and a new
 * token replaces the previous one.
 */
#[AsCommand(name: 'app:mcp-token', description: 'Gives a user a new token of the MCP endpoint (/audit/mcp) and prints it.')]
final readonly class McpTokenCommand
{
    public function __construct(private UserRepository $users, private EntityManagerInterface $em)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Email of the user')] string $email): int
    {
        $user = $this->users->findOneBy(['email' => $email]);
        if (null === $user) {
            $io->error(\sprintf('No user "%s".', $email));

            return Command::FAILURE;
        }

        $token = bin2hex(random_bytes(32));
        $user->setMcpTokenHash(hash('sha256', $token));
        $this->em->flush();

        $io->success(\sprintf('New token of %s, shown once (MCP clients send it as "Authorization: Bearer <token>" to /audit/mcp):', $email));
        $io->writeln($token);

        return Command::SUCCESS;
    }
}
