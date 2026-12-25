<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Model;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use Mautic\McpBundle\Entity\McpClient;

final class Client implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    public function __construct(
        private readonly McpClient $client
    )
    {
        $this->setIdentifier($client->getPublicId());
        $this->name           = $client->getName();
        $this->redirectUri    = $client->getRedirectUris();
        $this->isConfidential = $client->isConfidential();
    }

    public function record(): McpClient
    {
        return $this->client;
    }

    public function supportsGrantType(string $grantType): bool
    {
        // A client acts either for the people who allow it or for its own service user, never both.
        return null !== $this->client->getServiceUser()
            ? 'client_credentials' === $grantType
            : in_array($grantType, ['authorization_code', 'refresh_token'], true);
    }

    public function mayRequest(string $scope): bool
    {
        return [] === $this->client->getScopes() || in_array($scope, $this->client->getScopes(), true);
    }
}
