<?php

namespace App\Tests\Pages;

use App\Entity\Post;
use App\Entity\PostStatus;
use App\Factory\AuthorFactory;
use App\Factory\CommentFactory;
use App\Factory\PostFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The pages of the blog are open to guests; the histories and the last changes of the posts and authors are shown to
 * signed-in users only, told with the phrases and labels of the demo.
 */
final class BrowsingTest extends WebTestCase
{
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testTheHomePageListsThePublishedPostsOnly(): void
    {
        $client = self::createClient();
        PostFactory::createOne(['title' => 'Published one', 'status' => PostStatus::Published]);
        PostFactory::createOne(['title' => 'Still a draft']);

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Published one');
        self::assertStringNotContainsString('Still a draft', (string) $client->getResponse()->getContent());
    }

    public function testEveryListingAndFormOpensToAGuest(): void
    {
        $client = self::createClient();
        $post = PostFactory::createOne();
        $author = AuthorFactory::createOne();
        $tag = TagFactory::createOne();

        foreach (['/posts', '/posts/new', '/posts/'.$post->getId().'/edit', '/authors', '/authors/new', '/authors/'.$author->getId().'/edit', '/tags', '/tags/new', '/tags/'.$tag->getId().'/edit', '/login'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testAGuestIsInvitedToSignInInsteadOfReadingTheHistory(): void
    {
        $client = self::createClient();
        $post = PostFactory::createOne(['title' => 'Guest view']);

        $client->request('GET', '/posts/'.$post->getId());

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Guest view', $content);
        self::assertStringNotContainsString('data-dh-auditor-history', $content);
        // one invitation for the history, one for the last changes
        self::assertSame(2, substr_count($content, 'to see who changed what.'));
    }

    public function testASignedInUserReadsTheHistoryOfAPostAndOfItsComments(): void
    {
        $client = self::signedInClient();
        $post = PostFactory::createOne(['title' => 'Read me']);
        CommentFactory::createOne(['post' => $post, 'authorName' => 'Jane']);
        $post->setStatus(PostStatus::Published);
        self::flush();

        $client->request('GET', '/posts/'.$post->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-dh-auditor-history]');
        // newest first, with the phrases of translations/dh_auditor_history+intl-icu.en.yaml
        self::assertPageReads($client, 'moved “Read me” from Draft to Published', 'posted Jane’s comment', 'drafted the post “Read me”');
    }

    public function testTheTagsOfAPostReadWithTheirNames(): void
    {
        $client = self::signedInClient();
        $post = PostFactory::createOne(['title' => 'Read me']);
        $php = TagFactory::createOne(['name' => 'php']);
        $symfony = TagFactory::createOne(['name' => 'symfony']);
        $post->addTag($php)->addTag($symfony);
        self::flush();
        $post->removeTag($php);
        self::flush();

        $client->request('GET', '/posts/'.$post->getId());

        self::assertPageReads($client, 'untagged php from “Read me”', 'tagged “Read me” with php and symfony');
    }

    public function testTheTechnicalDetailsOfTheActionsAreForAdministratorsOnly(): void
    {
        $client = self::signedInClient(['ROLE_USER']);
        $post = PostFactory::createOne();

        $client->request('GET', '/posts/'.$post->getId());
        self::assertSelectorNotExists('[data-dh-auditor-details]');

        self::ensureKernelShutdown();
        $client = self::signedInClient(['ROLE_ADMIN'], 'admin@example.com');
        $client->request('GET', '/posts/'.$post->getId());
        self::assertSelectorExists('[data-dh-auditor-details]');
    }

    public function testTheHistoryOfAnAuthorTakesInTheirPosts(): void
    {
        $client = self::signedInClient();
        $author = AuthorFactory::createOne(['name' => 'Alice Martin']);
        $post = PostFactory::createOne(['title' => 'Her post', 'author' => $author]);
        $post->setStatus(PostStatus::Published);
        self::flush();

        $client->request('GET', '/authors/'.$author->getId());

        // the entries of a post belong to the history of its author (#[AuditRoot('author')] on Post)
        self::assertPageReads($client, 'History of Alice Martin and their posts', 'moved “Her post” from Draft to Published', 'drafted the post “Her post”', 'created author “Alice Martin”');
    }

    public function testTheDemoDataReadsWithTheLabelsAndPhrasesOfTheDemo(): void
    {
        self::loadDemoData();
        $post = self::getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()
            ->select('p')->from(Post::class, 'p')->where('p.coauthor IS NOT NULL')->andWhere('p.excerpt IS NOT NULL')
            ->orderBy('p.id')->setMaxResults(1)->getQuery()->getSingleResult();
        self::ensureKernelShutdown();
        $client = self::signedInClient(['ROLE_USER']);

        $client->request('GET', '/posts/'.$post->getId());
        self::assertPageReads($client, 'invited '.$post->getCoauthor()?->getName().' as co-author', 'Summary', 'assigned '.$post->getAuthor()?->getName().' as author');

        $client->request('GET', '/audit');
        self::assertPageReads($client, 'changed Colour of tag “php”: Violet → Purple', 'recorded the initial state of 15 tags');
    }

    public function testTheAuditViewerSendsAGuestToTheLoginPage(): void
    {
        $client = self::createClient();

        $client->request('GET', '/audit');

        self::assertResponseRedirects('/login');
    }
}
