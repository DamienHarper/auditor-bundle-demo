<?php

namespace App\Tests\Pages;

use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Verifiable integrity: app:fixtures:load seals the chained audit tables and records a verification, the viewer shows
 * it, and app:audit:tamper changes an entry that audit:verify then finds.
 */
final class IntegrityTest extends WebTestCase
{
    use DemoDatabase;
    use PageAssertions;

    private const array TABLES = ['author_audit', 'comment_audit', 'post_audit', 'tag_audit'];

    public function testTheDemoDataIsSealedVerifiedAndAnchored(): void
    {
        self::loadDemoData();
        $manager = new IntegrityManager(self::getContainer()->get(DoctrineProvider::class));

        foreach (self::TABLES as $table) {
            $record = $manager->getLastVerification($table);
            self::assertInstanceOf(VerificationRecord::class, $record, $table);
            self::assertTrue($record->valid, $table);
            self::assertTrue($record->anchored, $table);
            self::assertNotNull($record->signature, $table);
        }

        $anchored = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file((string) self::getContainer()->getParameter('app.audit_anchor'), FILE_IGNORE_NEW_LINES));
        self::assertSame(self::TABLES, array_column($anchored, 'audit_table'));
        self::assertSame([CheckpointKind::Seal->value], array_values(array_unique(array_column($anchored, 'kind'))));
    }

    public function testTheViewerShowsTheVerifiedTablesAndTheSealedActions(): void
    {
        self::loadDemoData();
        self::ensureKernelShutdown();
        $client = self::signedInClient(['ROLE_USER']);

        $crawler = $client->request('GET', '/audit');

        self::assertResponseIsSuccessful();
        $tables = $crawler->filter('[data-dh-auditor-integrity-table]');
        self::assertSame(self::TABLES, $tables->each(static fn (Crawler $table): string => (string) $table->attr('data-dh-auditor-integrity-table')));
        self::assertSame(['verified'], array_values(array_unique($tables->filter('[data-dh-auditor-integrity]')->each(static fn (Crawler $badge): string => (string) $badge->attr('data-dh-auditor-integrity')))));
        self::assertGreaterThan(0, $crawler->filter('[data-dh-auditor-action] [data-dh-auditor-sealed]')->count(), 'the recent actions are sealed');
    }

    public function testATamperedEntryIsFound(): void
    {
        self::loadDemoData();
        $application = new Application(self::bootKernel());

        $tamper = new CommandTester($application->find('app:audit:tamper'));
        $tamper->execute([]);
        $tamper->assertCommandIsSuccessful();
        $id = self::getContainer()->get(Connection::class)->fetchOne("SELECT MIN(id) FROM post_audit WHERE type = 'update'");
        self::assertStringContainsString(\sprintf('Entry #%d of post_audit', $id), $tamper->getDisplay());
        self::assertStringContainsString('audit:verify --anchor='.self::getContainer()->getParameter('app.audit_anchor'), $tamper->getDisplay());

        $verify = new CommandTester($application->find('audit:verify'));
        self::assertSame(1, $verify->execute(['entities' => ['App\Entity\Post']]));
        self::assertStringContainsString('modified_entry', $verify->getDisplay());

        self::ensureKernelShutdown();
        $client = self::signedInClient(['ROLE_USER']);
        $crawler = $client->request('GET', '/audit');
        self::assertSame('failed', $crawler->filter('[data-dh-auditor-integrity-table="post_audit"] [data-dh-auditor-integrity]')->attr('data-dh-auditor-integrity'));
    }

    public function testAnEntryWrittenBeforeTheChainIsLeftAlone(): void
    {
        self::loadDemoData();
        $application = new Application(self::bootKernel());
        $connection = self::getContainer()->get(Connection::class);
        $first = (int) $connection->fetchOne("SELECT MIN(id) FROM post_audit WHERE type = 'update'");
        // as in a table written before integrity was enabled
        $connection->executeStatement('UPDATE post_audit SET hash = NULL, previous_hash = NULL WHERE id <= ?', [$first]);
        $tamper = new CommandTester($application->find('app:audit:tamper'));

        self::assertSame(1, $tamper->execute(['--id' => $first]));
        self::assertStringContainsString('written before the chain started', $tamper->getDisplay());
        $tamper->execute([]);
        $tamper->assertCommandIsSuccessful();
        self::assertStringNotContainsString(\sprintf('Entry #%d of post_audit', $first), $tamper->getDisplay());
    }

    public function testAnEntryWithoutHashAfterTheStartOfTheChainIsChanged(): void
    {
        self::loadDemoData();
        $application = new Application(self::bootKernel());
        $connection = self::getContainer()->get(Connection::class);
        $last = (int) $connection->fetchOne("SELECT MAX(id) FROM post_audit WHERE type = 'update'");
        $connection->executeStatement('UPDATE post_audit SET hash = NULL WHERE id = ?', [$last]);
        $tamper = new CommandTester($application->find('app:audit:tamper'));

        $tamper->execute(['--id' => $last]);

        $tamper->assertCommandIsSuccessful();
        self::assertStringContainsString(\sprintf('Entry #%d of post_audit now tells', $last), $tamper->getDisplay());
    }

    public function testTamperingNeedsAnUpdate(): void
    {
        $tamper = new CommandTester(new Application(self::bootKernel())->find('app:audit:tamper'));

        self::assertSame(1, $tamper->execute([]));
        self::assertStringContainsString('run app:fixtures:load first', $tamper->getDisplay());
        self::assertSame(1, $tamper->execute(['--id' => 999999]));
        self::assertStringContainsString('No entry #999999 in post_audit.', $tamper->getDisplay());
    }
}
