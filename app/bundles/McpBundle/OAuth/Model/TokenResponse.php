<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Model;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/**
 * Names the granted scopes: the user may have allowed less than was asked for (RFC 6749, section 5.1).
 */
final class TokenResponse extends BearerTokenResponse
{
    /**
     * @return array<string, string>
     */
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        return ['scope' => implode(' ', array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $accessToken->getScopes()))];
    }
}
