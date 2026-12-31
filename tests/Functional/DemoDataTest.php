<?php

namespace App\Tests\Functional;

use App\Entity\Author;
use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\PostStatus;
use App\Entity\Tag;
use App\Entity\User;
use App\Tests\DemoDatabase;
use DH\Auditor\Model\Entry;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The demo data of `bin/console app:fixtures:load`: 19 lots, each in its own transaction, so each one is an action of the
 * audit trail.
 */
final class DemoDataTest extends KernelTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;

    public function testItLoadsTheBlog(): void
    {
        self::loadDemoData();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        self::assertSame(3, $em->getRepository(User::class)->count());
        self::assertSame(15, $em->getRepository(Author::class)->count());
        self::assertSame(15, $em->getRepository(Tag::class)->count());
        self::assertSame(60, $em->getRepository(Post::class)->count());
        self::assertSame(37, $em->getRepository(Post::class)->count(['status' => PostStatus::Published]));
        self::assertSame(8, $em->getRepository(Post::class)->count(['status' => PostStatus::Archived]));
        self::assertContains('ROLE_ADMIN', $em->getRepository(User::class)->findOneBy(['email' => 'admin@blog.com'])?->getRoles() ?? []);
    }

    public function testEachLotIsOneAction(): void
    {
        self::loadDemoData();

        $transactions = [];
        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $entity) {
            foreach (self::getAuditEntries($entity) as $entry) {
                $transactions[$entry->transactionId] = true;
            }
        }

        self::assertCount(19, $transactions);
    }

    public function testTheExistingTagsAreSnapshotted(): void
    {
        self::loadDemoData();
        $php = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Tag::class)->findOneBy(['name' => 'php']);

        $inserts = self::getAuditEntries(Tag::class, type: 'insert');

        self::assertCount(15, $inserts);
        self::assertNotContains(false, array_map(static fn (Entry $entry): bool => $entry->isSnapshot(), $inserts));
        self::assertAuditFieldChanged(Tag::class, $php->getId(), 'color', ['value' => '#8b5cf6', 'label' => 'Violet'], ['value' => '#9333ea', 'label' => 'Purple']);
    }

    public function testTheImportedCommentsCarryTheImportContext(): void
    {
        self::loadDemoData();

        $imported = array_values(array_filter(self::getAuditEntries(Comment::class, type: 'insert'), static fn (Entry $entry): bool => 'import' === ($entry->via['type'] ?? null)));

        self::assertNotEmpty($imported);
        self::assertSame(['type' => 'import', 'label' => 'Import batch #1', 'data' => ['file' => 'legacy-comments.csv']], $imported[0]->via);
        self::assertCount(1, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $imported)));
    }

    public function testTheArchivedPostsRecordTheirStatusChange(): void
    {
        self::loadDemoData();
        $archived = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Post::class)->findOneBy(['status' => PostStatus::Archived]);

        self::assertAuditFieldChanged(Post::class, $archived->getId(), 'status', 'published', 'archived');
    }

    public function testTheBulkArchivingIsAuditedAsADirectQuery(): void
    {
        self::loadDemoData();

        $direct = array_filter(self::getAuditEntries(Post::class), static fn (Entry $entry): bool => $entry->isDirect());

        self::assertCount(3, $direct);
        self::assertCount(1, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $direct)));
    }

    public function testReloadingTheDemoDataStartsOver(): void
    {
        self::loadDemoData();
        self::ensureKernelShutdown();
        self::loadDemoData();

        self::assertCount(60, self::getAuditEntries(Post::class, type: 'insert'));
        self::assertSame([], self::getAuditEntries(Post::class, type: 'remove'));
    }

    public function testTheDoctorFindsNothingThatPreventsTheAudit(): void
    {
        $doctor = new CommandTester(new Application(self::bootKernel())->find('audit:doctor'));

        $doctor->execute([]);

        $doctor->assertCommandIsSuccessful();
        self::assertSame(1, $doctor->execute(['entity' => User::class]), 'User is not audited');
    }

    public function testTheVolumeCommandAddsCommentsByBatches(): void
    {
        self::loadDemoData();
        $before = \count(self::getAuditEntries(Comment::class, type: 'insert'));

        $tester = new CommandTester(new Application(self::$kernel)->find('app:audit:volume'));
        $tester->execute(['count' => 250, '--batch' => 100]);

        $tester->assertCommandIsSuccessful();
        $inserts = \array_slice(self::getAuditEntries(Comment::class, type: 'insert'), 0, 250);
        self::assertCount($before + 250, self::getAuditEntries(Comment::class, type: 'insert'));
        self::assertCount(3, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $inserts)));
    }
}
