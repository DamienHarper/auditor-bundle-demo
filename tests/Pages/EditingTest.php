<?php

namespace App\Tests\Pages;

use App\Entity\Post;
use App\Entity\PostStatus;
use App\Entity\Tag;
use App\Factory\AuthorFactory;
use App\Factory\PostFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use App\Tests\PageAssertions;
use DH\Auditor\Model\Entry;
use DH\AuditorBundle\Test\AuditAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The forms of the blog: each submission is one action of the audit trail (one flush), blamed on the signed-in user
 * (or on nobody for a guest), and the invalid ones change nothing.
 */
final class EditingTest extends WebTestCase
{
    use AuditAssertionsTrait;
    use DemoDatabase;
    use Factories;
    use PageAssertions;

    public function testAPostAndItsTagsAreCreatedInOneActionBlamedOnTheUser(): void
    {
        $client = self::signedInClient(email: 'editor@example.com');
        $author = AuthorFactory::createOne();
        $tags = TagFactory::createMany(2);

        $client->request('GET', '/posts/new');
        $client->submitForm('Create Post', [
            'post[title]' => 'A new post',
            'post[body]' => 'Its body.',
            'post[status]' => PostStatus::Draft->value,
            'post[author]' => (string) $author->getId(),
            'post[tags]' => array_map(static fn ($tag): string => (string) $tag->getId(), $tags),
        ]);

        self::assertResponseRedirects('/posts');
        $post = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Post::class)->findOneBy(['title' => 'A new post']);
        $entries = self::getAuditEntries(Post::class, $post->getId());
        self::assertSame(['associate', 'associate', 'insert'], array_map(static fn (Entry $entry): string => $entry->type, $entries));
        self::assertCount(1, array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $entries)));
        self::assertSame(['editor@example.com'], array_values(array_unique(array_map(static fn (Entry $entry): ?string => $entry->username, $entries))));
    }

    public function testTheIpAddressOfTheEditorIsRecordedAnonymized(): void
    {
        $client = self::createClient();
        $tag = TagFactory::createOne();

        $client->request('GET', '/tags/'.$tag->getId().'/edit');
        $client->submitForm('Save Changes', ['tag[name]' => 'renamed'], serverParameters: ['REMOTE_ADDR' => '192.168.1.42']);

        // anonymize_ip in config/packages/dh_auditor.yaml
        self::assertSame('192.168.1.0', self::getAuditEntries(Tag::class, $tag->getId(), 'update')[0]->ip);
    }

    public function testAGuestEditsAPostAnonymously(): void
    {
        $client = self::createClient();
        $post = PostFactory::createOne();

        $client->request('GET', '/posts/'.$post->getId().'/edit');
        $client->submitForm('Save Changes', ['post[title]' => 'Retitled']);

        self::assertResponseRedirects('/posts/'.$post->getId());
        $update = self::getAuditEntries(Post::class, $post->getId(), 'update')[0];
        self::assertNull($update->userId);
        self::assertNull($update->username);
        self::assertAuditFieldChanged(Post::class, $post->getId(), 'title', $post->getTitle(), 'Retitled');
    }

    public function testAPostSavedFromTheBrowserWithItsTextUntouchedRecordsNoChange(): void
    {
        $client = self::createClient();
        $post = PostFactory::createOne(['body' => "First paragraph.\n\nSecond paragraph."]);

        // browsers send the line breaks of a textarea as CRLF (the crawler of the tests would send LF)
        $form = $client->request('GET', '/posts/'.$post->getId().'/edit')->selectButton('Save Changes')->form();
        $values = $form->getPhpValues();
        $values['post']['body'] = "First paragraph.\r\n\r\nSecond paragraph.";
        $client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/posts/'.$post->getId());
        self::assertAuditCount(0, Post::class, $post->getId(), 'update');
    }

    public function testAnInvalidPostIsRefused(): void
    {
        $client = self::createClient();

        $client->request('GET', '/posts/new');
        $client->submitForm('Create Post', ['post[title]' => '', 'post[body]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertAuditCount(0, Post::class);
    }
}
