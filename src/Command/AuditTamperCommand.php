<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:audit:tamper', description: 'Rewrites the author of an audit entry of a post in SQL, to see audit:verify find it.')]
final readonly class AuditTamperCommand
{
    private const string TABLE = 'post_audit';

    public function __construct(
        private Connection $connection,
        #[Autowire('%app.audit_anchor%')]
        private string $anchor,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Id of the entry of post_audit to change (default: the oldest chained update)')] ?int $id = null,
    ): int {
        $id ??= $this->connection->fetchOne('SELECT MIN(id) FROM '.self::TABLE." WHERE type = 'update' AND hash IS NOT NULL");
        $entry = false === $id || null === $id ? false : $this->connection->fetchAssociative('SELECT id, blame, hash FROM '.self::TABLE.' WHERE id = ?', [$id]);
        if (false === $entry) {
            $io->error(null === $id || false === $id ? 'No chained update in post_audit: run app:fixtures:load first.' : \sprintf('No entry #%d in post_audit.', $id));

            return Command::FAILURE;
        }

        // audit:verify tells the entries written before the chain started apart, without a violation
        if (null === $entry['hash'] && false === $this->connection->fetchOne('SELECT id FROM '.self::TABLE.' WHERE id < ? AND hash IS NOT NULL LIMIT 1', [$entry['id']])) {
            $io->error(\sprintf('Entry #%d of post_audit was written before the chain started: audit:verify would not report its change. Run app:fixtures:load first.', $entry['id']));

            return Command::FAILURE;
        }

        $blame = json_decode((string) $entry['blame'], true) ?: [];
        $blame['username'] = 'someone.else@blog.com';
        $this->connection->update(self::TABLE, ['blame' => json_encode($blame, JSON_THROW_ON_ERROR), 'blame_id' => null], ['id' => $entry['id']]);

        $io->success(\sprintf('Entry #%d of post_audit now tells that someone.else@blog.com made the change.', $entry['id']));
        $io->text([
            \sprintf('Run <info>bin/console audit:verify --anchor=%s</info>:', $this->anchor),
            'it reports the entry as modified (exit code 1) and records it, so the viewer shows post_audit with violations.',
            '<info>bin/console app:fixtures:load</info> starts over.',
        ]);

        return Command::SUCCESS;
    }
}
