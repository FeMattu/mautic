<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Repository;

use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Mautic\McpBundle\Entity\McpClient;
use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Entity\McpTokenRepository;
use Mautic\McpBundle\OAuth\Model\AccessToken;
use Mautic\McpBundle\OAuth\Model\AuthCode;
use Mautic\McpBundle\OAuth\Model\Client;
use Mautic\McpBundle\OAuth\Model\RefreshToken;
use Mautic\McpBundle\OAuth\Service\Settings;
use Mautic\UserBundle\Entity\User;
use Psr\Log\LoggerInterface;

/**
 * Every code and token is recorded, so each of them can be revoked at once.
 */
final readonly class GrantRepository implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, RefreshTokenRepositoryInterface
{
    /**
     * A client that repeats a request after a lost answer is refused, but keeps its access.
     */
    private const string RETRY_GRACE = '-30 seconds';

    public function __construct(
        private McpTokenRepository $tokens,
        private Settings $settings,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessToken($this->settings->issuer(), $this->settings->resource(), $this->settings->keyId());
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        // Client credentials: the token stands for the service user of the client.
        $userIdentifier ??= $clientEntity instanceof Client ? (string) $clientEntity->record()->getServiceUser()?->getId() : null;
        if (null !== $userIdentifier && '' !== $userIdentifier) {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->add(McpToken::TYPE_ACCESS, $accessTokenEntity->getIdentifier(), $accessTokenEntity->getClient(), $accessTokenEntity->getUserIdentifier(), $accessTokenEntity->getExpiryDateTime(), $accessTokenEntity->getScopes());
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->tokens->revoke(McpToken::hash($tokenId));
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return !$this->tokens->findFresh(McpToken::hash($tokenId))?->isUsable();
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->add(McpToken::TYPE_CODE, $authCodeEntity->getIdentifier(), $authCodeEntity->getClient(), $authCodeEntity->getUserIdentifier(), $authCodeEntity->getExpiryDateTime(), $authCodeEntity->getScopes());
    }

    public function revokeAuthCode(string $codeId): void
    {
        $this->spend($codeId);
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        return $this->isSpent($codeId);
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshToken();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $access = $refreshTokenEntity->getAccessToken();
        $this->add(McpToken::TYPE_REFRESH, $refreshTokenEntity->getIdentifier(), $access->getClient(), $access->getUserIdentifier(), $refreshTokenEntity->getExpiryDateTime(), $access->getScopes());
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        $this->spend($tokenId);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->isSpent($tokenId);
    }

    private function spend(string $id): void
    {
        if (!$this->tokens->revoke(McpToken::hash($id))) {
            throw OAuthServerException::invalidGrant('The code or token was used already.');
        }
    }

    /**
     * Codes and refresh tokens work once. Seeing one again means that somebody
     * else has a copy, so the whole grant ends (OAuth 2.1, section 4.3.1).
     */
    private function isSpent(string $id): bool
    {
        $token = $this->tokens->findFresh(McpToken::hash($id));
        if (null === $token) {
            return true;
        }
        if (null === $token->getRevokedAt()) {
            return false;
        }
        if (null !== $token->getClient() && $token->getRevokedAt() < new \DateTimeImmutable(self::RETRY_GRACE)) {
            $this->logger->warning('mcp: a used token was presented again, its grant is revoked', ['client' => $token->getClient()->getPublicId(), 'user' => $token->getUser()?->getId()]);
            $this->tokens->revokeGrant($token->getClient(), $token->getUser());
        }

        return true;
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    private function add(string $type, string $id, ClientEntityInterface $client, ?string $userId, \DateTimeImmutable $expires, array $scopes): void
    {
        \assert($client instanceof Client);
        $this->tokens->add(new McpToken(
            McpToken::hash($id),
            $type,
            // The database keeps local time; league works in the default time zone too.
            $expires,
            null === $userId ? null : $this->entityManager->getReference(User::class, (int) $userId),
            $this->entityManager->getReference(McpClient::class, $client->record()->getId()),
            array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes)),
        ));
    }
}
