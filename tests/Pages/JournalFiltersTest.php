<?php

namespace App\Tests\Pages;

use App\Entity\PostStatus;
use App\Entity\Tag;
use App\Entity\User;
use App\Factory\PostFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The filters of /history on what an entry records (auditor 5.2) and the counts of the last 30 days.
 */
final class JournalFiltersTest extends WebTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testTheActionsAreFilteredByOrigin(): void
    {
        $client = self::signedInClient();
        // made outside of any request: "system"
        TagFactory::createOne(['name' => 'quiet']);
        self::renameTag($client, TagFactory::createOne(['name' => 'web']), 'renamed on the web');

        $client->request('GET', '/history?origin=http');

        self::assertPageReads($client, '1 action', 'renamed on the web');
        self::assertStringNotContainsString('“quiet”', self::text($client));
        self::assertSelectorExists('select[name="origin"] option[value="http"][selected]');
    }

    public function testTheActionsOfTheGuestsAreFound(): void
    {
        $client = self::signedInClient();
        $tag = TagFactory::createOne(['name' => 'shared']);
        self::renameTag($client, $tag, 'by a reader');
        $client->request('GET', '/logout');
        self::renameTag($client, $tag, 'by a guest');

        $client->loginUser(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'reader@example.com']));
        $client->request('GET', '/history?who=anonymous');

        self::assertPageReads($client, '1 action', '“by a guest”');
        self::assertStringNotContainsString('“by a reader”', self::text($client));
    }

    public function testTheActionsMadeWhileActingAsAnotherUserAreFound(): void
    {
        $client = self::signedInClient(['ROLE_ADMIN'], 'admin@example.com');
        self::user('editor@blog.com', 'Editor User', ['ROLE_EDITOR']);
        $tag = TagFactory::createOne(['name' => 'acted']);
        self::renameTag($client, $tag, 'by the admin');

        // switch_user, as the "Act as Editor" link of the navigation bar
        $client->request('GET', '/?_switch_user=editor@blog.com');
        $client->followRedirect();
        self::assertPageReads($client, 'Acting as Editor User', 'Stop');
        self::renameTag($client, $tag, 'as the editor');
        $client->request('GET', '/?_switch_user=_exit');

        $update = self::getAuditEntries(Tag::class, $tag->getId(), 'update')[0];
        self::assertSame('editor@blog.com', $update->username);
        self::assertSame('admin@example.com', $update->impersonator['username'] ?? null);

        $client->request('GET', '/history?who=impersonated');
        self::assertPageReads($client, '1 action', '“as the editor”');
        self::assertStringNotContainsString('“by the admin”', self::text($client));
    }

    public function testOnlyAnAdministratorActsAsAnotherUser(): void
    {
        $client = self::signedInClient(['ROLE_EDITOR'], 'editor@example.com');
        self::user('viewer@blog.com', 'Viewer User', ['ROLE_USER']);

        $client->request('GET', '/');
        self::assertSelectorNotExists('a[title^="Act as"]');
        $client->request('GET', '/?_switch_user=viewer@blog.com');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheActionsAreFoundByTheValueTheySet(): void
    {
        $client = self::signedInClient();
        $archived = PostFactory::createOne(['title' => 'Old news', 'status' => PostStatus::Published]);
        PostFactory::createOne(['title' => 'Fresh news', 'status' => PostStatus::Published]);
        $archived->setStatus(PostStatus::Archived);
        self::flush();

        $client->request('GET', '/history?field=status&value=archived');

        self::assertPageReads($client, '1 action', 'moved “Old news” from Published to Archived');
        self::assertStringNotContainsString('Fresh news', self::text($client));
    }

    public function testTheActionsAreFoundByTheRouteThatMadeThem(): void
    {
        $client = self::signedInClient();
        $tag = TagFactory::createOne(['name' => 'routed']);
        self::renameTag($client, $tag, 'from the form');

        // the extra data of the entries hold the route of the request (extra_data_provider)
        self::assertSame(['route' => 'app_tag_edit'], self::getAuditEntries(Tag::class, $tag->getId(), 'update')[0]->extraData);

        $client->request('GET', '/history?route=app_tag_edit');
        self::assertPageReads($client, '1 action', '“from the form”');
        self::assertStringNotContainsString('created tag', self::text($client));
    }

    public function testTheFiltersAreKeptFromPageToPageAndInTheCounts(): void
    {
        $client = self::signedInClient();
        for ($i = 0; $i < 26; ++$i) {
            TagFactory::createOne();
        }
        PostFactory::createOne();

        $crawler = $client->request('GET', '/history?entity=App-Entity-Tag&origin=system');

        // 26 actions, 26 entries, all today
        self::assertPageReads($client, '26 actions · 26 entries in the last 30 days', 'Tag 26 / 26');
        self::assertSame('26', $crawler->filter('.activity-days li')->last()->attr('data-actions'));
        $older = $crawler->filter('a[rel="next"]')->attr('href');
        self::assertStringContainsString('entity=App-Entity-Tag', (string) $older);
        self::assertStringContainsString('origin=system', (string) $older);
    }

    public function testTheCountsLeaveOutTheActionsOlderThan30Days(): void
    {
        $client = self::signedInClient();
        $old = TagFactory::createOne(['name' => 'ancient']);
        TagFactory::createOne(['name' => 'recent']);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement('UPDATE tag_audit SET created_at = ? WHERE object_id = ?', [new \DateTimeImmutable('-40 days')->format('Y-m-d H:i:s.u'), (string) $old->getId()]);

        $client->request('GET', '/history?entity=App-Entity-Tag');

        // the journal lists both, the counts only the recent one
        self::assertPageReads($client, '1 action · 1 entry in the last 30 days', '“recent”', '“ancient”');
    }

    public function testAValueIsSearchedAsTyped(): void
    {
        $client = self::signedInClient();
        $post = PostFactory::createOne(['title' => 'Plain']);
        $post->setTitle(' Padded ');
        self::flush();

        $client->request('GET', '/history?field=title&value=%20Padded%20');
        self::assertPageReads($client, '1 action');
        $client->request('GET', '/history?field=title&value=Padded');
        self::assertPageReads($client, '0 actions');
    }

    public function testTheCountsAreShownOnTheFirstPageOnly(): void
    {
        $client = self::signedInClient();
        for ($i = 0; $i < 26; ++$i) {
            TagFactory::createOne();
        }

        $crawler = $client->request('GET', '/history');
        self::assertSelectorExists('.activity');
        $client->request('GET', (string) $crawler->filter('a[rel="next"]')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.activity');
    }

    public function testFiltersTheFormCannotSendAreRefused(): void
    {
        $client = self::signedInClient();

        foreach (['/history?origin=mars', '/history?origin[]=http', '/history?who=everybody', '/history?field=status', '/history?value=archived', '/history?field=st%22atus&value=x'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(400, $url);
        }
    }

    private static function renameTag(KernelBrowser $client, Tag $tag, string $name): void
    {
        $client->request('GET', '/tags/'.$tag->getId().'/edit');
        $client->submitForm('Save Changes', ['tag[name]' => $name]);
        self::assertResponseRedirects('/tags');
    }

    /**
     * @param list<string> $roles
     */
    private static function user(string $email, string $name, array $roles): User
    {
        $user = new User()->setEmail($email)->setName($name)->setRoles($roles)->setPassword('unused');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private static function text(KernelBrowser $client): string
    {
        return (string) preg_replace('/\s+/u', ' ', $client->getCrawler()->filter('body')->text());
    }
}
