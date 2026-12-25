<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Controller;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\McpBundle\OAuth\Model\User;
use Mautic\McpBundle\OAuth\Repository\ScopeRepository;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;
use Mautic\McpBundle\OAuth\Service\Psr7Bridge;
use Mautic\McpBundle\OAuth\Service\ServerFactory;
use Mautic\McpBundle\OAuth\Service\Settings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Authorization endpoint. It lives under /s/, so Mautic's own login
 * (password or SAML SSO) authenticates the user before consent is shown.
 */
final class AuthorizeController
{
    private const SESSION_KEY = 'mcp_oauth.pending';

    private const CSRF_ID     = 'mcp_oauth_consent';

    public function __construct(
        private readonly Settings $settings,
        private readonly ScopeRegistry $registry,
        private readonly ServerFactory $factory,
        private readonly Psr7Bridge $bridge,
        private readonly UserHelper $userHelper,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly AuditLogModel $auditLog,
        private readonly CorePermissions $security,
        private readonly ScopeRepository $scopes,
        private readonly TranslatorInterface $translator,
        private readonly Environment $twig,
    ) {
    }

    public function authorizeAction(Request $request): Response
    {
        if (!$this->settings->isConfigured()) {
            return new Response('OAuth is not configured on this instance.', 503, ['Content-Type' => 'text/plain']);
        }
        $user = $this->userHelper->getUser();
        if (null === $user || !$user->getId()) {
            return new Response('Not logged in.', 401, ['Content-Type' => 'text/plain']);
        }
        if (!$this->security->isGranted('mcp:access:use')) {
            return new Response($this->translator->trans('mautic.mcp.authorize.forbidden'), 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        if ($request->isMethod('POST')) {
            return $this->decide($request, (string) $user->getId());
        }

        $query = $request->query->all();
        try {
            $authRequest = $this->validate($request, $query);
        } catch (OAuthServerException $e) {
            return $this->errorResponse($e);
        }

        $authRequest->setScopes($this->offered($authRequest));
        $txn                    = bin2hex(random_bytes(16));
        $pending                = $request->getSession()->get(self::SESSION_KEY, []);
        $pending                = array_slice(is_array($pending) ? $pending : [], -4, null, true);
        $pending[$txn]          = ['query' => $query, 'at' => time()];
        $request->getSession()->set(self::SESSION_KEY, $pending);

        return $this->consentPage($authRequest, $txn, $user->getName(), $user->getEmail());
    }

    private function decide(Request $request, string $userId): Response
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_ID, (string) $request->request->get('_token')))) {
            return new Response('Invalid CSRF token.', 400, ['Content-Type' => 'text/plain']);
        }
        $txn     = (string) $request->request->get('txn');
        $pending = $request->getSession()->get(self::SESSION_KEY, []);
        $entry   = is_array($pending) ? ($pending[$txn] ?? null) : null;
        if (!is_array($entry) || $entry['at'] < time() - 600) {
            return new Response('Authorization request expired. Start again from your client.', 400, ['Content-Type' => 'text/plain']);
        }
        unset($pending[$txn]);
        $request->getSession()->set(self::SESSION_KEY, $pending);

        try {
            $authRequest = $this->validate($request, $entry['query']);
            $approved    = 'approve' === $request->request->get('decision');
            // The user may grant fewer scopes than requested (checkboxes).
            // Default scopes are always kept; the others only when ticked.
            $ticked = (array) ($request->request->all()['scopes'] ?? []);
            $authRequest->setScopes(array_values(array_filter(
                $this->offered($authRequest),
                fn ($scope): bool => $this->registry->isDefault($scope->getIdentifier()) || in_array($scope->getIdentifier(), $ticked, true)
            )));
            $authRequest->setUser(new User($userId));
            $authRequest->setAuthorizationApproved($approved);

            $this->auditLog->writeToLog([
                'bundle'    => 'mcp',
                'object'    => 'client',
                'objectId'  => 0,
                'action'    => $approved ? 'authorize' : 'deny',
                'details'   => [
                    'client_id'   => $authRequest->getClient()->getIdentifier(),
                    'client_name' => $authRequest->getClient()->getName(),
                    'scopes'      => array_map(fn ($s) => $s->getIdentifier(), $authRequest->getScopes()),
                ],
                'ipAddress' => $request->getClientIp(),
            ]);

            $response = $this->factory->server()->completeAuthorizationRequest($authRequest, $this->bridge->newResponse());
        } catch (OAuthServerException $e) {
            return $this->errorResponse($e);
        }

        return $this->withIssuer($this->bridge->toSymfony($response));
    }

    /**
     * Run league's validation plus the OAuth 2.1 / MCP specific rules:
     * PKCE with S256 only (no "plain", no missing method) and an RFC 8707
     * resource indicator that names this server's MCP endpoint.
     *
     * @param array<string, mixed> $query
     */
    private function validate(Request $request, array $query): AuthorizationRequestInterface
    {
        $authRequest = $this->factory->server()->validateAuthorizationRequest($this->bridge->toPsr($request, $query)->withMethod('GET'));

        $redirect = $authRequest->getRedirectUri() ?? $authRequest->getClient()->getRedirectUri()[0] ?? null;
        if (null !== $redirect && null !== $authRequest->getState()) {
            $redirect .= (str_contains($redirect, '?') ? '&' : '?').http_build_query(['state' => $authRequest->getState()]);
        }

        if ('S256' !== ($query['code_challenge_method'] ?? null)) {
            throw new OAuthServerException('PKCE with code_challenge_method=S256 is required.', 3, 'invalid_request', 400, 'code_challenge_method must be S256', $redirect);
        }
        if (isset($query['resource']) && rtrim((string) $query['resource'], '/') !== $this->settings->resource()) {
            throw new OAuthServerException('The requested resource is not served by this authorization server.', 3, 'invalid_target', 400, null, $redirect);
        }

        return $authRequest;
    }

    private function errorResponse(OAuthServerException $e): Response
    {
        // Only redirect back if league validated the redirect URI.
        if ($e->hasRedirect()) {
            return $this->withIssuer($this->bridge->toSymfony($e->generateHttpResponse($this->bridge->newResponse())));
        }

        return new Response(
            sprintf("Authorization request rejected: %s\n%s\n", $e->getErrorType(), $e->getHint() ?? $e->getMessage()),
            $e->getHttpStatusCode(),
            ['Content-Type' => 'text/plain; charset=utf-8']
        );
    }

    /**
     * The scopes this client may have; the default ones if it asked for none.
     *
     * @return list<ScopeEntityInterface>
     */
    private function offered(AuthorizationRequestInterface $authRequest): array
    {
        return $this->scopes->finalizeScopes($authRequest->getScopes(), 'authorization_code', $authRequest->getClient());
    }

    /**
     * RFC 9207: names the issuer in the answer, against mix-up attacks.
     */
    private function withIssuer(Response $response): Response
    {
        $location = (string) $response->headers->get('Location');
        if ('' !== $location) {
            $response->headers->set('Location', $location.(str_contains($location, '?') ? '&' : '?').http_build_query(['iss' => $this->settings->issuer()]));
        }

        return $response;
    }

    private function consentPage(AuthorizationRequestInterface $authRequest, string $txn, string $userName, string $email): Response
    {
        $groups = [];
        foreach ($authRequest->getScopes() as $scope) {
            $id                                    = $scope->getIdentifier();
            $groups[$this->registry->group($id)][] = [
                'id'          => $id,
                'description' => $this->registry->description($id),
                'required'    => $this->registry->isDefault($id),
                'optIn'       => $this->registry->isOptIn($id),
            ];
        }

        return new Response($this->twig->render('@MauticMcp/Authorize/consent.html.twig', [
            'client' => $authRequest->getClient()->getName(),
            'host'   => (string) parse_url((string) ($authRequest->getRedirectUri() ?? $authRequest->getClient()->getRedirectUri()[0] ?? ''), PHP_URL_HOST),
            'user'   => $userName,
            'email'  => $email,
            'groups' => $groups,
            'token'  => $this->csrf->getToken(self::CSRF_ID)->getValue(),
            'txn'    => $txn,
        ]), 200, [
            'Cache-Control'           => 'no-store',
            'X-Frame-Options'         => 'DENY',
            'Referrer-Policy'         => 'no-referrer',
            'Content-Security-Policy' => "form-action 'self' https: http://localhost:* http://127.0.0.1:*; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
