<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Security;

use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Entity\McpTokenRepository;
use Mautic\UserBundle\Entity\User;

/**
 * Tokens a user creates for a program that cannot sign in with OAuth.
 */
final readonly class PersonalTokenFactory
{
    /**
     * Recognisable, so secret scanners can find a leaked token.
     */
    public const string PREFIX = 'mautic_mcp_';

    public function __construct(
        private McpTokenRepository $tokens
    )
    {
    }

    /**
     * @param list<string> $scopes
     *
     * @return string the token; it cannot be shown again
     */
    public function create(User $user, string $name, array $scopes, int $days): string
    {
        $token = self::PREFIX.bin2hex(random_bytes(32));
        $this->tokens->add(new McpToken(McpToken::hash($token), McpToken::TYPE_PERSONAL, new \DateTimeImmutable(sprintf('+%d days', $days)), $user, null, $scopes, $name));

        return $token;
    }
}
