<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Mautic\McpBundle\OAuth\Model\Client;
use Mautic\McpBundle\OAuth\Model\Scope;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;

final readonly class ScopeRepository implements ScopeRepositoryInterface
{
    public function __construct(
        private ScopeRegistry $registry
    )
    {
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $this->registry->has($identifier) ? new Scope($identifier) : null;
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     *
     * @return list<ScopeEntityInterface>
     */
    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if ([] === $scopes) {
            $scopes = array_map(static fn (string $name): Scope => new Scope($name), $this->registry->defaults());
        }

        return array_values(array_filter(
            $scopes,
            fn (ScopeEntityInterface $scope): bool => $this->registry->has($scope->getIdentifier())
                && $clientEntity instanceof Client
                && $clientEntity->mayRequest($scope->getIdentifier())
        ));
    }
}
