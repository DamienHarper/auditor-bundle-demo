<?php

namespace App\Tests\Pages;

use App\Entity\User;
use App\Factory\AuthorFactory;
use App\Factory\TagFactory;
use App\Tests\DemoDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;

/**
 * The MCP server of the audit log over HTTP (/audit/mcp): a client authenticates with the token of a user
 * (bin/console app:mcp-token) and reads as that user, without the redacted fields.
 */
final class McpTest extends WebTestCase
{
    use DemoDatabase;
    use Factories;

    public function testAClientWithoutTokenIsAskedForOne(): void
    {
        $client = self::createClient();

        self::call($client, null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testAnUnknownTokenIsRefused(): void
    {
        $client = self::createClient();

        self::call($client, 'not-a-token', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAViewerIsForbidden(): void
    {
        $client = self::createClient();
        $token = self::token('viewer@blog.com', ['ROLE_USER']);

        self::call($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        // dh_auditor.mcp.http.required_role: ROLE_EDITOR
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnEditorReadsTheAuditLogWithoutTheRedactedFields(): void
    {
        $token = self::token('editor@blog.com', ['ROLE_EDITOR']);
        $client = self::createClient();
        $author = AuthorFactory::createOne(['name' => 'Alice Martin', 'email' => 'alice@example.com']);
        // a change made in the pages: its entry holds the route of the request
        $tag = TagFactory::createOne(['name' => 'before']);
        $client->loginUser(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'editor@blog.com']));
        $client->request('GET', '/tags/'.$tag->getId().'/edit');
        $client->submitForm('Save Changes', ['tag[name]' => 'renamed in the form']);
        self::assertResponseRedirects('/tags');

        $tools = self::call($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseIsSuccessful();
        self::assertContains('search_entries', array_column($tools['tools'], 'name'));
        self::assertContains('count_entries', array_column($tools['tools'], 'name'));

        $history = self::call($client, $token, self::tool('get_entity_history', ['entity' => 'Author', 'id' => (string) $author->getId()]));
        self::assertFalse($history['isError'] ?? false);
        self::assertStringContainsString('created author “Alice Martin”', (string) $history['content'][0]['text']);
        self::assertSame('[redacted]', $history['structuredContent']['entries'][0]['changes']['email']['new'] ?? null);
        self::assertStringNotContainsString('alice@example.com', (string) json_encode($history));

        $search = self::call($client, $token, self::tool('search_entries', ['values' => [['field' => 'email', 'value' => 'alice@example.com']]]));
        self::assertTrue($search['isError']);

        // expose_extra_data: the route of the request can be searched
        $byRoute = self::call($client, $token, self::tool('search_entries', ['extraData' => ['route' => 'app_tag_edit']]));
        self::assertFalse($byRoute['isError'] ?? false, (string) json_encode($byRoute));
        self::assertSame(['app_tag_edit'], array_column(array_column($byRoute['structuredContent']['entries'], 'extra_data'), 'route'));
    }

    public function testTheTokenCommandReplacesThePreviousToken(): void
    {
        $first = self::token('editor@blog.com', ['ROLE_EDITOR']);
        $second = self::token('editor@blog.com', ['ROLE_EDITOR']);
        $client = self::createClient();

        self::call($client, $first, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseStatusCodeSame(401);
        self::call($client, $second, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseIsSuccessful();
    }

    /**
     * A new token of the user, made by app:mcp-token (the user is created when missing).
     *
     * @param list<string> $roles
     */
    private static function token(string $email, array $roles): string
    {
        $kernel = self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        if (null === $em->getRepository(User::class)->findOneBy(['email' => $email])) {
            $em->persist(new User()->setEmail($email)->setName($email)->setRoles($roles)->setPassword('unused'));
            $em->flush();
        }

        $tester = new CommandTester(new Application($kernel)->find('app:mcp-token'));
        $tester->execute(['email' => $email]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/^([0-9a-f]{64})$/m', $tester->getDisplay(), $matches));
        self::ensureKernelShutdown();

        return $matches[1];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function tool(string $name, array $arguments): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]];
    }

    /**
     * Posts a JSON-RPC message and returns the "result" of the answer, if any.
     *
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private static function call(KernelBrowser $client, ?string $token, array $message): array
    {
        $client->request('POST', '/audit/mcp', server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25',
            'HTTP_AUTHORIZATION' => null === $token ? null : 'Bearer '.$token,
        ]), content: json_encode($message, \JSON_THROW_ON_ERROR));

        $response = $client->getResponse();
        if (200 !== $response->getStatusCode()) {
            return [];
        }
        $body = (string) $response->getContent();
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $body, $matches);
            $body = $matches[1] ?? '';
        }

        $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded['result'] ?? null, $body);

        return $decoded['result'];
    }
}
