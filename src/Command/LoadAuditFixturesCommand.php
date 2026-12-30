<?php

declare(strict_types=1);

namespace App\Command;

use App\DataFixtures\AppFixtures;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Charge les fixtures de démo en préservant les transactions d'audit distinctes.
 *
 * La commande doctrine:fixtures:load enveloppe tout le chargement dans un
 * wrapInTransaction(), ce qui fait que tous les flush() partagent la même
 * transaction SQL et donc le même transaction_id dans l'audit.
 *
 * Cette commande appelle AppFixtures::load() directement, sans transaction
 * englobante, afin que chaque flush() dispose de sa propre transaction SQL
 * et de son propre transaction_id d'audit.
 */
#[AsCommand(
    name: 'app:fixtures:load',
    description: 'Charge les fixtures de démo avec des transactions d\'audit distinctes (19 lots).',
)]
class LoadAuditFixturesCommand extends Command
{
    /** Tables d'audit à vider avant le rechargement */
    private const AUDIT_TABLES = ['author_audit', 'post_audit', 'comment_audit', 'tag_audit'];

    /** Index des racines d'audit (#[AuditRoot]), alimenté à l'écriture des entrées */
    private const AUDIT_ROOT_TABLE = 'audit_root';

    /** Chain heads, checkpoints and verification records of the chained tables */
    private const INTEGRITY_TABLES = ['audit_chain', 'audit_checkpoint', 'audit_verification'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AppFixtures $fixtures,
        #[Autowire('%app.audit_anchor%')]
        private readonly string $anchor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('no-reset', null, InputOption::VALUE_NONE, 'Ne pas vider la base avant le chargement');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Chargement des fixtures de démo');

        if (!$input->getOption('no-reset')) {
            $this->purge($io);
        }

        $io->section('Chargement des fixtures (19 lots)');

        // Appel DIRECT sans wrapInTransaction() : chaque flush() sera
        // sa propre transaction SQL et générera un transaction_id unique.
        $this->fixtures->load($this->em);

        if (!$this->seal($io, $output)) {
            $io->error('Les tables chaînées n\'ont pas pu être vérifiées.');

            return Command::FAILURE;
        }

        $io->success('Fixtures chargées avec succès !');

        $this->printStats($io);

        return Command::SUCCESS;
    }

    private function purge(SymfonyStyle $io): void
    {
        $io->section('Vidage de la base de données');

        // Vider les tables ORM (entités métier) ; hors flush, le DELETE sur Post est audité (direct_queries: audit),
        // ses entrées partent avec les tables d'audit vidées ensuite
        $purger = new ORMPurger($this->em);
        $purger->purge();

        // Vider les tables d'audit (non gérées par l'ORM)
        $connection = $this->em->getConnection();
        foreach ([...self::AUDIT_TABLES, self::AUDIT_ROOT_TABLE, ...self::INTEGRITY_TABLES] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        // emptied with audit_checkpoint: audit:verify reports a checkpoint of the copy that the database no longer has
        if (false === @file_put_contents($this->anchor, '')) {
            throw new \RuntimeException(\sprintf('La copie ancrée des checkpoints (%s) n\'a pas pu être vidée.', $this->anchor));
        }

        $io->text('Base vidée (entités + audit).');
    }

    private function seal(SymfonyStyle $io, OutputInterface $output): bool
    {
        $io->section('Intégrité : scellement et vérification des tables chaînées');

        // auditor never creates the anchored copy: it is created empty once, when integrity is set up. Once there are
        // checkpoints, a missing copy is left for audit:verify to report.
        if (!is_file($this->anchor) && 0 === (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_checkpoint') && !@touch($this->anchor)) {
            throw new \RuntimeException(\sprintf('La copie ancrée des checkpoints (%s) n\'a pas pu être créée.', $this->anchor));
        }

        $application = $this->getApplication();
        \assert(null !== $application);

        // fails too when a timestamp authority cannot be reached, after sealing
        if (Command::SUCCESS !== $application->find('audit:checkpoint')->run(new ArrayInput([]), $output)) {
            $io->warning('audit:checkpoint a échoué : les tables ne sont peut-être pas toutes scellées.');
        }

        return Command::SUCCESS === $application->find('audit:verify')->run(new ArrayInput(['--anchor' => $this->anchor]), $output);
    }

    private function printStats(SymfonyStyle $io): void
    {
        $connection = $this->em->getConnection();

        $entities = [
            'user' => '"user"',
            'author' => 'author',
            'tag' => 'tag',
            'post' => 'post',
            'comment' => 'comment',
        ];

        $io->section('Statistiques');
        $rows = [];
        foreach ($entities as $label => $table) {
            $n = $connection->fetchOne('SELECT count(*) FROM '.$table);
            $rows[] = [$label, $n];
        }

        $auditRows = [];
        foreach (self::AUDIT_TABLES as $table) {
            $total = $connection->fetchOne('SELECT count(*) FROM '.$table);
            $txCount = $connection->fetchOne('SELECT count(DISTINCT transaction_id) FROM '.$table);
            $auditRows[] = [$table, $total, $txCount];
        }

        $io->table(['Table', 'Enregistrements'], $rows);
        $io->table(['Table d\'audit', 'Entrées totales', 'Transactions distinctes'], $auditRows);
        $io->text(\sprintf('Index des racines (%s) : %d lignes.', self::AUDIT_ROOT_TABLE, $connection->fetchOne('SELECT count(*) FROM '.self::AUDIT_ROOT_TABLE)));
    }
}
