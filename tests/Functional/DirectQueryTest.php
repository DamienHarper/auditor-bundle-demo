<?php

namespace App\Tests\Functional;

use App\Entity\Post;
use App\Entity\PostStatus;
use App\Factory\AuthorFactory;
use App\Factory\PostFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use DH\Auditor\Model\Entry;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Archive the published posts" runs one DQL UPDATE, outside of a flush: the "direct_queries" option of Post audits it.
 */
final class DirectQueryTest extends WebTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testTheBulkUpdateIsAuditedPostByPost(): void
    {
        $client = self::signedInClient(email: 'editor@example.com');
        $author = AuthorFactory::createOne();
        $published = PostFactory::createMany(2, ['author' => $author, 'status' => PostStatus::Published]);
        $draft = PostFactory::createOne(['author' => $author, 'status' => PostStatus::Draft]);
        $other = PostFactory::createOne(['author' => AuthorFactory::createOne(), 'status' => PostStatus::Published]);

        $client->request('GET', '/authors/'.$author->getId());
        $client->submitForm('Archive the published posts');

        self::assertResponseRedirects('/authors/'.$author->getId());
        $entries = self::getAuditEntries(Post::class, type: 'update');
        self::assertCount(2, $entries);
        self::assertCount(1, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $entries)));
        foreach ($published as $post) {
            $entry = self::getAuditEntries(Post::class, $post->getId(), 'update')[0];
            self::assertTrue($entry->isDirect());
            self::assertSame('editor@example.com', $entry->username);
            self::assertAuditFieldChanged(Post::class, $post->getId(), 'status', 'published', 'archived');
        }
        self::assertSame([], self::getAuditEntries(Post::class, $draft->getId(), 'update'));
        self::assertSame([], self::getAuditEntries(Post::class, $other->getId(), 'update'));

        $client->followRedirect();
        self::assertPageReads($client, '2 posts archived.');
        self::assertSelectorNotExists('form[action$="/archive-posts"]');
    }
}
