<?php

namespace App\Security;

use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The user of an MCP client, found by the SHA-256 of its bearer token (bin/console app:mcp-token): the server of the
 * audit log reads as that user, with their "view" roles.
 */
final readonly class McpTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(private UserRepository $users)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $user = $this->users->findOneBy(['mcpTokenHash' => hash('sha256', $accessToken)]);
        if (null === $user) {
            throw new BadCredentialsException('Invalid token.');
        }

        return new UserBadge($user->getUserIdentifier());
    }
}
