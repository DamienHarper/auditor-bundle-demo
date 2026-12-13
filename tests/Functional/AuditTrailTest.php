<?php

namespace App\Tests\Functional;

use App\Entity\Author;
use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\PostStatus;
use App\Entity\Tag;
use App\Factory\AuthorFactory;
use App\Factory\CommentFactory;
use App\Factory\PostFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * What the audit trail records for the entities of the blog: their configuration (labels, roots, ignored fields) and
 * the changes Doctrine makes for them (deletions of posts and their comments).
 */
final class AuditTrailTest extends KernelTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;
    use Factories;

    public function testAPostIsRecordedWithItsTitleAsLabelAndWithoutItsTimestamps(): void
    {
        $post = PostFactory::createOne(['title' => 'Why audit?']);

        self::assertAuditCount(1, Post::class, $post->getId(), 'insert');
        $entry = self::getAuditEntries(Post::class, $post->getId())[0];
        self::assertSame('Why audit?', $entry->getDiffSource()['label'] ?? null);
        self::assertArrayNotHasKey('createdAt', $entry->getDiffs());
        self::assertArrayNotHasKey('updatedAt', $entry->getDiffs());
        self::assertAuditFieldChanged(Post::class, $post->getId(), 'status', null, PostStatus::Draft->value);
    }

    public function testACommentIsLabelledAfterItsAuthor(): void
    {
        $comment = CommentFactory::createOne(['authorName' => 'Jane Doe', 'post' => PostFactory::createOne()]);

        self::assertSame('Jane Doe’s comment', self::getAuditEntries(Comment::class, $comment->getId())[0]->getDiffSource()['label'] ?? null);
    }

    public function testTheAuthorOfAPostIsRecordedWithItsName(): void
    {
        $post = PostFactory::createOne();
        $alice = AuthorFactory::createOne(['name' => 'Alice Martin']);

        $post->setAuthor($alice);
        self::flush();

        $change = self::getAuditEntries(Post::class, $post->getId(), 'update')[0]->getDiffs()['author'] ?? null;
        self::assertNull($change['old'] ?? null);
        self::assertSame('Alice Martin', $change['new']['label'] ?? null);
    }

    public function testTheEmailOfAnAuthorIsRecordedWithoutItsValues(): void
    {
        $author = AuthorFactory::createOne(['email' => 'alice@example.com']);

        $author->setEmail('alice.martin@example.com');
        self::flush();

        // #[Audit\Mask] on Author::$email: the change is kept, not the addresses
        self::assertAuditFieldChanged(Author::class, $author->getId(), 'email', '***', '***');
        self::assertAuditFieldChanged(Author::class, $author->getId(), 'name', null, $author->getName());
    }

    public function testTheColourOfATagIsRecordedWithItsName(): void
    {
        $tag = TagFactory::createOne(['color' => '#8b5cf6']);

        $tag->setColor('#9333ea');
        self::flush();

        self::assertAuditFieldChanged(Tag::class, $tag->getId(), 'color', ['value' => '#8b5cf6', 'label' => 'Violet'], ['value' => '#9333ea', 'label' => 'Purple']);
    }

    public function testTheTagsOfAPostAreRecordedWithTheirRelationAndNames(): void
    {
        $post = PostFactory::createOne();
        $php = TagFactory::createOne(['name' => 'php']);
        $symfony = TagFactory::createOne(['name' => 'symfony']);

        $post->addTag($php)->addTag($symfony);
        self::flush();
        $post->removeTag($php);
        self::flush();

        self::assertAuditCount(2, Post::class, $post->getId(), 'associate');
        self::assertAuditCount(1, Post::class, $post->getId(), 'dissociate');
        $dissociation = self::getAuditEntries(Post::class, $post->getId(), 'dissociate')[0];
        self::assertSame('tags', $dissociation->getDiffSource()['field'] ?? null);
        self::assertSame('php', $dissociation->getDiffTarget()['label'] ?? null);
    }

    public function testDeletingAPostDeletesItsCommentsInTheSameAction(): void
    {
        $post = PostFactory::createOne();
        CommentFactory::createMany(2, ['post' => $post]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        $em->remove($em->find(Post::class, $post->getId()));
        $em->flush();

        self::assertAuditCount(1, Post::class, $post->getId(), 'remove');
        self::assertAuditCount(2, Comment::class, type: 'remove');
        $removals = [...self::getAuditEntries(Post::class, type: 'remove'), ...self::getAuditEntries(Comment::class, type: 'remove')];
        self::assertCount(1, array_unique(array_map(static fn ($entry): ?string => $entry->transactionId, $removals)));
    }
}
