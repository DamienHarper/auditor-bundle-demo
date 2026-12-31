<?php

namespace App\Assistant;

use App\Entity\Post;
use App\Entity\PostStatus;
use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;
use DH\Auditor\User\UserInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A scripted stand-in for an AI agent that finishes the posts of an editor with two tools. No model is called, so the
 * demo needs no API key; what matters here is how the changes of its tools are recorded: attributed to the agent, on
 * behalf of a user.
 *
 * An agent of Symfony AI needs none of this: auditor-bundle opens the same context around each of its tools.
 */
final readonly class EditorialAssistant
{
    public const string NAME = 'editorial-assistant';

    public function __construct(private EntityManagerInterface $em, private BlameContextStack $blameContextStack)
    {
    }

    /**
     * Writes the missing summaries, then publishes the posts: two tool calls, so two actions of one run.
     *
     * @param list<Post>         $posts
     * @param string|null        $run   identifier of the run, by which its actions are found and reverted together
     * @param UserInterface|null $user  the user the assistant acts for (default: the current one)
     */
    public function finish(array $posts, ?string $run = null, ?UserInterface $user = null): void
    {
        $run ??= bin2hex(random_bytes(8));

        $this->callTool('write_summaries', $run, $user, static function () use ($posts): void {
            foreach ($posts as $post) {
                $post->setExcerpt($post->getExcerpt() ?? mb_strimwidth((string) $post->getBody(), 0, 160, '…'));
            }
        });
        $this->callTool('publish_posts', $run, $user, static function () use ($posts): void {
            foreach ($posts as $post) {
                $post->setStatus(PostStatus::Published);
            }
        });
    }

    /**
     * @param \Closure(): void $tool
     */
    private function callTool(string $name, string $run, ?UserInterface $user, \Closure $tool): void
    {
        $this->blameContextStack->run(
            BlameContext::agent(self::NAME, $name, 'call_'.bin2hex(random_bytes(6)), $run, user: $user),
            function () use ($tool): void {
                $tool();
                $this->em->flush();
            },
        );
    }
}
