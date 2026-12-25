<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Security;

use Firebase\JWT\Key;
use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Entity\McpTokenRepository;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;
use Mautic\McpBundle\OAuth\Service\Settings;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Mcp\Server\Transport\Http\OAuth\JwtTokenValidator;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Accepts OAuth access tokens (signed JWTs) and personal tokens. Both must
 * still be on record: revoking one takes effect with the next request.
 */
final readonly class TokenValidator implements AuthorizationTokenValidatorInterface
{
    public function __construct(
        private Settings $settings,
        private McpTokenRepository $tokens,
        private ScopeRegistry $scopes,
        private RequestStack $requestStack,
    ) {
    }

    public function validate(#[\SensitiveParameter] string $accessToken): AuthorizationResult
    {
        if (str_starts_with($accessToken, PersonalTokenFactory::PREFIX)) {
            return $this->accept(McpToken::hash($accessToken), McpToken::TYPE_PERSONAL);
        }

        $result = (new JwtTokenValidator(
            issuer: $this->settings->issuer(),
            audience: $this->settings->resource(),
            keys: [$this->settings->keyId() => new Key($this->settings->publicKeyPem(), 'RS256')],
            algorithms: ['RS256'],
            tokenType: 'at+jwt',
            leeway: 30,
        ))->validate($accessToken);
        if (!$result->isAllowed()) {
            return $result;
        }

        return $this->accept(McpToken::hash((string) ($result->getAccessToken()?->getClaims()['jti'] ?? '')), McpToken::TYPE_ACCESS);
    }

    private function accept(string $id, string $type): AuthorizationResult
    {
        $token = $this->tokens->findFresh($id);
        if (null === $token || $type !== $token->getType() || !$token->isUsable() || null === $token->getUser()) {
            return AuthorizationResult::unauthorized('invalid_token', 'The token is expired or revoked.');
        }
        $this->tokens->touch($token, $this->requestStack->getCurrentRequest()?->getClientIp());

        return AuthorizationResult::allow(new AccessToken(
            array_values(array_filter($token->getScopes(), $this->scopes->has(...))),
            [
                'sub'       => (string) $token->getUser()->getId(),
                'client_id' => $token->getClient()?->getPublicId() ?? 'personal token: '.$token->getName(),
            ]
        ));
    }
}
