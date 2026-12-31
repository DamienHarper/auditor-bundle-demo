<?php

namespace App\Tests\Pages;

use App\DataFixtures\AppFixtures;
use App\Entity\Post;
use App\Entity\PostStatus;
use App\Factory\PostFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use DH\Auditor\Model\Entry;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;

/**
 * The changes of the editorial assistant are attributed to it, for the user who asked, and reverted from the viewer or
 * all together with audit:revert.
 */
final class AssistantTest extends WebTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testItsChangesAreAttributedToItForTheUser(): void
    {
        $client = self::signedInClient(email: 'editor@example.com');
        $post = PostFactory::createOne(['status' => PostStatus::Draft, 'excerpt' => null]);

        $client->request('GET', '/posts/'.$post->getId());
        $client->submitForm('Ask the assistant to publish');

        self::assertResponseRedirects('/posts/'.$post->getId());
        $updates = self::getAuditEntries(Post::class, $post->getId(), 'update');
        self::assertSame(['editor@example.com', 'editor@example.com'], array_map(static fn (Entry $entry): ?string => $entry->username, $updates));
        self::assertSame(['agent', 'agent'], array_map(static fn (Entry $entry): string => $entry->via['type'], $updates));
        self::assertSame(['publish_posts', 'write_summaries'], array_map(static fn (Entry $entry): string => $entry->via['data']['tool'], $updates));
        self::assertCount(2, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $updates)));
        self::assertCount(1, array_unique(array_map(static fn (Entry $entry): string => $entry->via['data']['run'], $updates)));

        $client->request('GET', '/history?origin=agent');
        self::assertPageReads($client, '2 actions', 'Agent “editorial-assistant” (for editor@example.com)');
    }

    public function testAGuestCannotAskIt(): void
    {
        $client = self::createClient();
        $post = PostFactory::createOne(['status' => PostStatus::Draft]);

        $client->request('GET', '/posts/'.$post->getId());
        self::assertSelectorNotExists('form[action$="/assistant"]');
        $client->request('POST', '/posts/'.$post->getId().'/assistant');

        self::assertResponseRedirects('/login');
    }

    public function testItLeavesAPostArchivedMeanwhile(): void
    {
        $client = self::signedInClient();
        $post = PostFactory::createOne(['status' => PostStatus::Draft, 'excerpt' => null]);
        $client->request('GET', '/posts/'.$post->getId());
        self::post($post->getId())->setStatus(PostStatus::Archived);
        self::flush();

        $client->submitForm('Ask the assistant to publish');

        self::assertSame(PostStatus::Archived, self::statusOf($post->getId()));
        $client->followRedirect();
        self::assertPageReads($client, 'The assistant only finishes drafts.');
    }

    public function testAnAdministratorRevertsOneOfItsActionsFromTheViewer(): void
    {
        $client = self::signedInClient(['ROLE_ADMIN'], 'admin@example.com');
        $post = PostFactory::createOne(['status' => PostStatus::Draft, 'excerpt' => null]);
        $client->request('GET', '/posts/'.$post->getId());
        $client->submitForm('Ask the assistant to publish');
        $published = self::getAuditEntries(Post::class, $post->getId(), 'update')[0]->transactionId;

        $client->request('GET', '/audit/transaction/'.$published);
        $crawler = $client->clickLink('Revert…');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('form[action*="/revert"], form[method="post"]')->last()->form());

        self::assertSame(PostStatus::Draft, self::statusOf($post->getId()));
        $revert = self::getAuditEntries(Post::class, $post->getId(), 'update')[0];
        self::assertSame('revert', $revert->via['type']);
        self::assertSame('admin@example.com', $revert->username);
    }

    public function testAnotherUserIsNotOfferedTheRevert(): void
    {
        $client = self::signedInClient(['ROLE_EDITOR']);
        $post = PostFactory::createOne();
        $created = self::getAuditEntries(Post::class, $post->getId())[0]->transactionId;

        $client->request('GET', '/audit/transaction/'.$created);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Revert…', (string) $client->getResponse()->getContent());
        $client->request('GET', '/audit/transaction/'.$created.'/revert');

        self::assertResponseStatusCodeSame(403);
    }

    public function testItsWholeRunIsRevertedByTheCommand(): void
    {
        self::loadDemoData();
        $application = new Application(self::bootKernel());
        $runs = static fn (): array => array_filter(self::getAuditEntries(Post::class, type: 'update'), static fn (Entry $entry): bool => 'agent' === ($entry->via['type'] ?? null));
        self::assertCount(10, $runs(), 'the summary and the publication of 5 posts');
        $id = (int) array_values($runs())[0]->objectId;

        $revert = new CommandTester($application->find('audit:revert'));
        $revert->execute(['--agent-run' => AppFixtures::ASSISTANT_RUN, '--no-confirm' => true]);

        $revert->assertCommandIsSuccessful();
        self::assertSame(PostStatus::Draft, self::statusOf($id));
        self::assertNull(self::post($id)->getExcerpt());
    }

    private static function statusOf(int $id): PostStatus
    {
        return self::post($id)->getStatus();
    }

    private static function post(int $id): Post
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(Post::class, $id);
    }
}
