<?php

namespace App\Tests;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Helpers of the page tests (a WebTestCase).
 */
trait PageAssertions
{
    /**
     * A browser signed in as a new user of the demo ("ROLE_USER" reads the audits, "ROLE_ADMIN" also their technical
     * details).
     *
     * @param list<string> $roles
     */
    protected static function signedInClient(array $roles = [], string $email = 'reader@example.com'): KernelBrowser
    {
        $client = static::createClient();
        $user = new User()->setEmail($email)->setName('Reader')->setRoles($roles)->setPassword('unused');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);

        return $client;
    }

    /**
     * Asserts that the page reads the given phrases, in this order: its text without the tags, scripts and styles, the whitespace
     * collapsed and none inside the quotes (the auditor phrases wrap the labels in elements of their own).
     */
    protected static function assertPageReads(KernelBrowser $client, string ...$phrases): void
    {
        $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $client->getResponse()->getContent())), \ENT_QUOTES | \ENT_HTML5));
        $text = str_replace(['“ ', ' ”', ' ’', ' ,', ' :'], ['“', '”', '’', ',', ':'], (string) $text);

        $offset = 0;
        foreach ($phrases as $phrase) {
            $position = mb_strpos($text, $phrase, $offset);
            self::assertNotFalse($position, \sprintf('The page does not read "%s" (after the phrases before it).', $phrase));
            $offset = $position + mb_strlen($phrase);
        }
    }
}
