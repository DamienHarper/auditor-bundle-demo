<?php

namespace App\Tests\Pages;

use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\Tag;
use App\Factory\AuthorFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * /history: the journal of the blog built in the application, one line per action across the audit tables, read by
 * pages of 25 with a cursor.
 */
final class AuditHistoryTest extends WebTestCase
{
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testAGuestIsSentToTheLoginPage(): void
    {
        $client = self::createClient();

        $client->request('GET', '/history');

        self::assertResponseRedirects('/login');
    }

    public function testAnActionOnSeveralEntitiesIsOneLine(): void
    {
        $client = self::signedInClient();
        $author = AuthorFactory::createOne(['name' => 'Alice Martin']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tag = new Tag()->setName('together')->setColor('#8b5cf6');
        $post = new Post()->setTitle('Together')->setBody('Its body.')->setAuthor($author)->addTag($tag);
        $comment = new Comment()->setAuthorName('Jane')->setBody('Nice.')->setPost($post);
        array_map($em->persist(...), [$tag, $post, $comment]);
        $em->flush();

        $client->request('GET', '/history');

        self::assertResponseIsSuccessful();
        self::assertSame(2, self::actionCount($client));
        // the author also records the post added to their posts (the inverse side of the association)
        self::assertSame([['App\Entity\Author', 'App\Entity\Comment', 'App\Entity\Post', 'App\Entity\Tag'], ['App\Entity\Author']], self::actionEntities($client));
        self::assertPageReads($client, 'Audit History', 'drafted the post “Together”', 'created author “Alice Martin”');
    }

    public function testTheActionsAreReadByPagesOf25(): void
    {
        $client = self::signedInClient();
        AuthorFactory::createOne();
        $tags = self::tagsInActionsOfTheirOwn(26);

        // the filter is kept from page to page
        $first = $client->request('GET', '/history?entity=App-Entity-Tag');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('← Newest', (string) $client->getResponse()->getContent());
        self::assertSame(25, self::actionCount($client));
        self::assertPageReads($client, 'created tag “'.$tags[25]->getName().'”');

        $client->click($first->filter('a[rel="next"]')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '← Newest');
        self::assertSelectorNotExists('a[rel="next"]');
        self::assertSame(1, self::actionCount($client));
        self::assertPageReads($client, 'created tag “'.$tags[0]->getName().'”');
    }

    public function testTheActionsAreFilteredByEntity(): void
    {
        $client = self::signedInClient();
        AuthorFactory::createOne();
        TagFactory::createOne();

        $crawler = $client->request('GET', '/history?entity=App-Entity-Tag');

        self::assertSame([['App\Entity\Tag']], self::actionEntities($client));
        self::assertSame('Tag', $crawler->filter('select[name="entity"] option[selected]')->text());
        self::assertCount(1, $crawler->filter('a[href="/audit/export?format=csv&entity=App-Entity-Tag"]'));

        // an unknown entity reads them all
        $client->request('GET', '/history?entity=User');
        self::assertSame(2, self::actionCount($client));
    }

    public function testAnInvalidCursorIsRefused(): void
    {
        $client = self::signedInClient();

        foreach (['/history?after=nope', '/history?after[]=nope', '/history?entity[]=App-Entity-Tag'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(400, $url);
        }
    }

    public function testAPageLeftEmptyLeadsBackToTheNewestActions(): void
    {
        $client = self::signedInClient();
        $tags = self::tagsInActionsOfTheirOwn(26);
        $older = $client->request('GET', '/history')->filter('a[rel="next"]')->link();
        // the oldest action is pruned in the meantime
        self::getContainer()->get(Connection::class)->delete('tag_audit', ['object_id' => (string) $tags[0]->getId()]);

        $client->click($older);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('No audit entries found.', $content);
        self::assertStringNotContainsString('to load the demo data', $content);
        self::assertStringContainsString('← Newest', $content);
    }

    public function testTheTechnicalDetailsAreForAdministratorsOnly(): void
    {
        $client = self::signedInClient(['ROLE_USER']);
        TagFactory::createOne();

        $client->request('GET', '/history');
        self::assertSelectorNotExists('[data-dh-auditor-details]');

        self::ensureKernelShutdown();
        $client = self::signedInClient(['ROLE_ADMIN'], 'admin@example.com');
        $client->request('GET', '/history');
        self::assertSelectorExists('[data-dh-auditor-details]');
    }

    public function testTheExportLinkStreamsTheEntriesOfTheEntity(): void
    {
        $client = self::signedInClient();
        $tag = TagFactory::createOne(['name' => 'exported']);

        $client->request('GET', '/audit/export?format=csv&entity=App-Entity-Tag');

        self::assertResponseIsSuccessful();
        $csv = (string) $client->getInternalResponse()->getContent();
        self::assertStringContainsString('exported', $csv);
        self::assertStringContainsString((string) $tag->getId(), $csv);
    }

    /**
     * @return list<Tag> tags created one by one, so one action each
     */
    private static function tagsInActionsOfTheirOwn(int $count): array
    {
        $tags = [];
        for ($i = 0; $i < $count; ++$i) {
            $tags[] = TagFactory::createOne();
        }

        return $tags;
    }

    private static function actionCount(KernelBrowser $client): int
    {
        return substr_count((string) $client->getResponse()->getContent(), 'data-dh-auditor-action=');
    }

    /**
     * @return list<list<string>> the entities of each action, sorted
     */
    private static function actionEntities(KernelBrowser $client): array
    {
        preg_match_all('/data-dh-auditor-entities="([^"]*)"/', (string) $client->getResponse()->getContent(), $matches);

        return array_map(static function (string $entities): array {
            $list = explode(' ', html_entity_decode($entities));
            sort($list);

            return $list;
        }, $matches[1]);
    }
}
