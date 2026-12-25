<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Mautic\McpBundle\Entity\McpClientRepository;
use Mautic\McpBundle\OAuth\Model\Client;

final readonly class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(
        private McpClientRepository $clients
    )
    {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $this->clients->findByPublicId($clientIdentifier);

        return null === $client ? null : new Client($client);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->clients->findByPublicId($clientIdentifier);
        if (null === $client || (null !== $grantType && !(new Client($client))->supportsGrantType($grantType))) {
            return false;
        }

        return !$client->isConfidential() || $client->verifySecret((string) $clientSecret);
    }
}
