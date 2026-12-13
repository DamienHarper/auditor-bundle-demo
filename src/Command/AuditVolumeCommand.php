<?php

namespace App\Command;

use App\Entity\Comment;
use App\Entity\Post;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Adds comments to the posts of the demo, by batches of one flush each (one action each), to see how the viewer
 * reads large audit tables: the entity stream by cursor, its counts in cache, the details loaded when opened.
 */
#[AsCommand(name: 'app:audit:volume', description: 'Adds comments to the posts, by batches (one action each), to fill the audit tables.')]
final readonly class AuditVolumeCommand
{
    private const array NAMES = ['Alex Morgan', 'Sam Lee', 'Jordan Blake', 'Robin Diaz', 'Casey Kim', 'Taylor Brooks'];

    private const array SENTENCES = [
        'Thanks for the write-up, it saved me an afternoon.',
        'Could you add an example with a nested relation?',
        'This matches what we see in production.',
        'I would love a follow-up on the trade-offs.',
        'Clear and to the point.',
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Number of comments to add')] int $count,
        #[Option('Comments per flush (one action each)')] int $batch = 500,
    ): int {
        $postIds = $this->em->getRepository(Post::class)->createQueryBuilder('p')->select('p.id')->getQuery()->getSingleColumnResult();
        if ([] === $postIds || $count < 1 || $batch < 1) {
            $io->error([] === $postIds ? 'No post: run app:fixtures:load first.' : 'The count and the batch size must be positive.');

            return Command::FAILURE;
        }

        $io->progressStart($count);
        for ($done = 0; $done < $count; $done += $size) {
            $size = min($batch, $count - $done);
            for ($i = 0; $i < $size; ++$i) {
                // no Faker: Foundry is a dev dependency, and the command also runs in prod
                $comment = new Comment()
                    ->setAuthorName(self::NAMES[array_rand(self::NAMES)])
                    ->setBody(\sprintf('Volume comment %s: %s', bin2hex(random_bytes(4)), self::SENTENCES[array_rand(self::SENTENCES)]))
                    ->setPost($this->em->getReference(Post::class, $postIds[array_rand($postIds)]));
                $this->em->persist($comment);
            }
            $this->em->flush();
            $this->em->clear();
            $io->progressAdvance($size);
        }
        $io->progressFinish();
        $io->success(\sprintf('%d comments added, in %d actions.', $count, (int) ceil($count / $batch)));

        return Command::SUCCESS;
    }
}
