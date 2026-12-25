<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Controller;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\CryptoException;
use League\OAuth2\Server\Exception\OAuthServerException;
use Mautic\McpBundle\Entity\McpClient;
use Mautic\McpBundle\Entity\McpClientRepository;
use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Entity\McpTokenRepository;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;
use Mautic\McpBundle\OAuth\Service\Psr7Bridge;
use Mautic\McpBundle\OAuth\Service\RedirectUriPolicy;
use Mautic\McpBundle\OAuth\Service\ServerFactory;
use Mautic\McpBundle\OAuth\Service\Settings;
use Mautic\McpBundle\Security\RateLimiter;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Public endpoints of the authorization server: metadata (RFC 8414),
 * JWKS, dynamic client registration (RFC 7591), token, revocation (RFC 7009).
 */
final class OAuthController
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ScopeRegistry $registry,
        private readonly ServerFactory $factory,
        private readonly McpClientRepository $clients,
        private readonly McpTokenRepository $tokens,
        private readonly RateLimiter $limiter,
        private readonly RedirectUriPolicy $redirectPolicy,
        private readonly Psr7Bridge $bridge,
        private readonly UrlGeneratorInterface $router,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function metadataAction(): Response
    {
        if (!$this->settings->isConfigured()) {
            return $this->notConfigured();
        }
        $issuer      = $this->settings->issuer();
        $authMethods = [McpClient::AUTH_NONE, McpClient::AUTH_BASIC, McpClient::AUTH_POST];

        return $this->json(array_filter([
            'issuer'                                => $issuer,
            'authorization_endpoint'                => $issuer.$this->path('mautic_mcp_oauth_authorize'),
            'token_endpoint'                        => $issuer.$this->path('mautic_mcp_oauth_token'),
            'registration_endpoint'                 => $this->settings->registrationAllowed() ? $issuer.$this->path('mautic_mcp_oauth_register') : null,
            'revocation_endpoint'                   => $issuer.$this->path('mautic_mcp_oauth_revoke'),
            'jwks_uri'                              => $issuer.$this->path('mautic_mcp_oauth_jwks'),
            'scopes_supported'                      => $this->registry->names(),
            'response_types_supported'              => ['code'],
            'response_modes_supported'              => ['query'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token', 'client_credentials'],
            'token_endpoint_auth_methods_supported' => $authMethods,
            'revocation_endpoint_auth_methods_supported' => $authMethods,
            'code_challenge_methods_supported'      => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ], static fn (mixed $value): bool => null !== $value), 200, ['Cache-Control' => 'public, max-age=300']);
    }

    public function jwksAction(): Response
    {
        if (!$this->settings->isConfigured()) {
            return $this->notConfigured();
        }

        return $this->json(['keys' => [$this->settings->publicJwk()]], 200, ['Cache-Control' => 'public, max-age=300']);
    }

    public function registerAction(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->cors(new Response('', 204));
        }
        if (!$this->settings->isConfigured()) {
            return $this->notConfigured();
        }
        if (!$this->settings->registrationAllowed()) {
            return $this->json(['error' => 'access_denied', 'error_description' => 'Registration is closed. Ask the Mautic administrator for a client id.'], 403);
        }
        if (null !== $wait = $this->limiter->registration($request)) {
            return $this->tooManyRequests($wait);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->registrationError('invalid_client_metadata', 'Request body must be a JSON object.');
        }

        $redirectUris = $data['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || [] === $redirectUris || count($redirectUris) > 10) {
            return $this->registrationError('invalid_redirect_uri', 'redirect_uris must list 1 to 10 URIs.');
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri) || !$this->redirectPolicy->isAllowed($uri)) {
                return $this->registrationError('invalid_redirect_uri', sprintf('Redirect URI not allowed: %s', is_string($uri) ? $uri : gettype($uri)));
            }
        }
        // Other grants and response types are ignored: the response lists what the client got (RFC 7591, section 3.2.1).
        if (!in_array('authorization_code', (array) ($data['grant_types'] ?? ['authorization_code']), true)) {
            return $this->registrationError('invalid_client_metadata', 'Only the authorization code grant can be registered.');
        }
        $authMethod = $data['token_endpoint_auth_method'] ?? McpClient::AUTH_NONE;
        if (!in_array($authMethod, [McpClient::AUTH_NONE, McpClient::AUTH_BASIC, McpClient::AUTH_POST], true)) {
            $authMethod = McpClient::AUTH_NONE;
        }

        $this->clients->purgeUnused();
        $name   = is_string($data['client_name'] ?? null) && '' !== trim($data['client_name']) ? mb_substr(trim($data['client_name']), 0, 191) : 'MCP client';
        $secret = McpClient::AUTH_NONE === $authMethod ? null : bin2hex(random_bytes(32));
        $client = new McpClient(
            bin2hex(random_bytes(16)),
            $name,
            array_values($redirectUris),
            [],
            null === $secret ? null : McpClient::hashSecret($secret),
            $authMethod,
            true,
        );
        $this->clients->saveEntity($client);
        $this->logger->info('mcp: registered client', ['client_id' => $client->getPublicId(), 'name' => $name]);

        return $this->json([
            'client_id'                  => $client->getPublicId(),
            'client_id_issued_at'        => $client->getDateAdded()->getTimestamp(),
            'client_name'                => $name,
            'redirect_uris'              => $client->getRedirectUris(),
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => $authMethod,
            'scope'                      => implode(' ', $this->registry->names()),
        ] + (null === $secret ? [] : ['client_secret' => $secret, 'client_secret_expires_at' => 0]), 201, ['Cache-Control' => 'no-store']);
    }

    public function tokenAction(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->cors(new Response('', 204));
        }
        if (!$this->settings->isConfigured()) {
            return $this->notConfigured();
        }
        if (null !== $wait = $this->limiter->token($request)) {
            return $this->tooManyRequests($wait);
        }
        $resource = $request->request->get('resource');
        if (null !== $resource && rtrim((string) $resource, '/') !== $this->settings->resource()) {
            return $this->json(['error' => 'invalid_target', 'error_description' => 'Unknown resource.'], 400, ['Cache-Control' => 'no-store']);
        }

        try {
            $response = $this->factory->server()->respondToAccessTokenRequest($this->bridge->toPsr($request), $this->bridge->newResponse());
            $this->clients->touch($this->clientCredentials($request)[0]);
            if (1 === random_int(1, 50)) {
                $this->tokens->purgeExpired();
            }
        } catch (OAuthServerException $e) {
            $response = $e->generateHttpResponse($this->bridge->newResponse());
        } catch (\Throwable $e) {
            $this->logger->error('mcp: token endpoint failed', ['exception' => $e]);
            $response = OAuthServerException::serverError('Token request failed.')->generateHttpResponse($this->bridge->newResponse());
        }

        return $this->cors($this->bridge->toSymfony($response));
    }

    /**
     * RFC 7009. Revoking an access or refresh token ends the whole grant: all
     * tokens the user gave this client stop working at once.
     */
    public function revokeAction(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->cors(new Response('', 204));
        }
        if (!$this->settings->isConfigured()) {
            return $this->notConfigured();
        }
        if (null !== $wait = $this->limiter->token($request)) {
            return $this->tooManyRequests($wait);
        }
        $token = (string) $request->request->get('token', '');
        if ('' === $token) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'token is required.'], 400);
        }

        $record           = $this->tokens->find(McpToken::hash($this->tokenId($token)));
        $client           = $record?->getClient();
        [$id, $secret]    = $this->clientCredentials($request);
        if (null !== $client) {
            if (('' !== $id && !hash_equals($client->getPublicId(), $id)) || ($client->isConfidential() && !$client->verifySecret($secret))) {
                return $this->json(['error' => 'invalid_client'], 401);
            }
            $this->tokens->revokeGrant($client, $record->getUser());
        }

        // Per RFC 7009 the response is 200 whether or not the token was known.
        return $this->cors(new Response('', 200, ['Cache-Control' => 'no-store']));
    }

    /**
     * The random identifier inside an access (JWT) or refresh token (encrypted); knowing it proves possession.
     */
    private function tokenId(#[\SensitiveParameter] string $token): string
    {
        if (3 === count($parts = explode('.', $token))) {
            $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

            return is_array($claims) ? (string) ($claims['jti'] ?? '') : '';
        }

        try {
            $payload = json_decode(Crypto::decryptWithPassword($token, $this->settings->encryptionKey()), true);
        } catch (CryptoException) {
            return '';
        }

        return is_array($payload) ? (string) ($payload['refresh_token_id'] ?? '') : '';
    }

    /**
     * @return array{string, string} client id and secret from the Authorization header or the body
     */
    private function clientCredentials(Request $request): array
    {
        if (null !== $request->getUser() && '' !== $request->getUser()) {
            return [urldecode($request->getUser()), urldecode((string) $request->getPassword())];
        }

        return [(string) $request->request->get('client_id', ''), (string) $request->request->get('client_secret', '')];
    }

    private function tooManyRequests(int $wait): Response
    {
        return $this->json(['error' => 'temporarily_unavailable', 'error_description' => 'Too many requests.'], 429, ['Retry-After' => (string) $wait]);
    }

    private function path(string $route): string
    {
        return $this->router->generate($route, [], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    private function notConfigured(): Response
    {
        return $this->json(['error' => 'temporarily_unavailable', 'error_description' => 'OAuth is not configured on this instance.'], 503);
    }

    private function registrationError(string $error, string $description): Response
    {
        return $this->json(['error' => $error, 'error_description' => $description], 400);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private function json(array $data, int $status, array $headers = []): Response
    {
        $response = new JsonResponse($data, $status, $headers);
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES);

        return $this->cors($response);
    }

    /**
     * Browser-based clients (MCP inspectors) call these endpoints cross-origin; no cookies are involved.
     */
    private function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, MCP-Protocol-Version');

        return $response;
    }
}
