<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\McpBundle\Entity\McpClient;
use Mautic\McpBundle\Entity\McpClientRepository;
use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Entity\McpTokenRepository;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;
use Mautic\McpBundle\OAuth\Service\KeyManager;
use Mautic\McpBundle\OAuth\Service\Settings;
use Mautic\McpBundle\Security\PersonalTokenFactory;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Settings > Integrations > AI assistants: the address to connect to, the
 * connected applications, personal tokens and, for administrators, OAuth
 * clients and the main switch.
 */
final class ManageController extends CommonController
{
    private const string CSRF_ID     = 'mcp_manage';

    private const string SESSION_KEY = 'mautic.mcp.reveal';

    private const array  LIFETIMES   = [30, 90, 365];

    public function indexAction(
        Request $request,
        Settings $settings,
        ScopeRegistry $scopes,
        McpClientRepository $clients,
        McpTokenRepository $tokens,
        UserRepository $users,
        CsrfTokenManagerInterface $csrf,
    ): Response {
        $user    = $this->requireUser();
        $isAdmin = $user->isAdmin();
        // Secrets are shown once, right after they were created.
        $reveal = $request->getSession()->remove(self::SESSION_KEY);

        $response = $this->delegateView([
            'contentTemplate' => '@MauticMcp/Manage/index.html.twig',
            'viewParameters'  => [
                'enabled'   => $settings->isConfigured(),
                'endpoint'  => $settings->resource(),
                'isPublic'  => $this->isPublic($settings->issuer()),
                'issuer'    => $settings->issuer(),
                'isAdmin'   => $isAdmin,
                'reveal'    => $reveal,
                'scopes'    => $scopes->all(),
                'lifetimes' => self::LIFETIMES,
                'personal'  => $tokens->findPersonal($user),
                'connected' => $tokens->findConnected($isAdmin ? null : $user),
                'clients'   => $isAdmin ? $clients->findManual() : [],
                'users'     => $isAdmin ? $users->findBy(['isPublished' => true], ['username' => 'ASC']) : [],
                'csrf'      => $csrf->getToken(self::CSRF_ID)->getValue(),
            ],
            'passthroughVars' => [
                'activeLink'    => '#mautic_mcp_index',
                'mauticContent' => 'mcp',
                'route'         => $this->generateUrl('mautic_mcp_index'),
            ],
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function operationAction(
        Request $request,
        string $operation,
        KeyManager $keys,
        ScopeRegistry $scopes,
        McpClientRepository $clients,
        McpTokenRepository $tokens,
        PersonalTokenFactory $personalTokens,
        CsrfTokenManagerInterface $csrf,
        AuditLogModel $auditLog,
    ): RedirectResponse {
        $user = $this->requireUser();
        if (!$csrf->isTokenValid(new CsrfToken(self::CSRF_ID, (string) $request->request->get('_token')))) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }
        if (!in_array($operation, ['token-create', 'token-revoke', 'app-disconnect'], true) && !$user->isAdmin()) {
            $this->throwAccessDenied();
        }

        $details = match ($operation) {
            'enable'         => $this->run($keys->enable(...)),
            'disable'        => $this->run($keys->disable(...)),
            'rotate-keys'    => $this->run($keys->rotate(...)),
            'token-create'   => $this->createToken($request, $user, $scopes, $personalTokens),
            'token-revoke'   => $this->revokeToken($request, $user, $tokens),
            'app-disconnect' => $this->disconnect($request, $user, $tokens),
            'client-create'  => $this->createClient($request, $scopes, $clients),
            'client-secret'  => $this->renewSecret($request, $clients, $tokens),
            'client-delete'  => $this->deleteClient($request, $clients),
            default          => throw new BadRequestHttpException('Unknown operation.'),
        };
        if (null !== $details) {
            $auditLog->writeToLog(['bundle' => 'mcp', 'object' => 'settings', 'objectId' => 0, 'action' => $operation, 'details' => $details, 'ipAddress' => $request->getClientIp()]);
            $this->addFlashMessage('mautic.mcp.flash.'.str_replace('-', '_', $operation));
        }

        return $this->redirectToRoute('mautic_mcp_index');
    }

    /**
     * @return array<string, mixed>
     */
    private function run(callable $change): array
    {
        $change();

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function createToken(Request $request, User $user, ScopeRegistry $scopes, PersonalTokenFactory $personalTokens): ?array
    {
        $name    = $this->name($request);
        $allowed = $this->scopes($request, $scopes);
        $days    = $request->request->getInt('days');
        if (null === $name || !in_array($days, self::LIFETIMES, true)) {
            return $this->invalid();
        }
        $token = $personalTokens->create($user, $name, $allowed, $days);
        $request->getSession()->set(self::SESSION_KEY, ['token' => $token]);

        return ['name' => $name, 'scopes' => $allowed, 'days' => $days];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function revokeToken(Request $request, User $user, McpTokenRepository $tokens): ?array
    {
        $token = $tokens->find((string) $request->request->get('id'));
        if (null === $token || McpToken::TYPE_PERSONAL !== $token->getType() || $token->getUser()?->getId() !== $user->getId()) {
            return $this->invalid();
        }
        $tokens->revoke($token->getId());

        return ['name' => $token->getName()];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function disconnect(Request $request, User $user, McpTokenRepository $tokens): ?array
    {
        $token = $tokens->find((string) $request->request->get('id'));
        if (null === $token?->getClient() || (!$user->isAdmin() && $token->getUser()?->getId() !== $user->getId())) {
            return $this->invalid();
        }
        $tokens->revokeGrant($token->getClient(), $token->getUser());

        return ['client_id' => $token->getClient()->getPublicId(), 'client_name' => $token->getClient()->getName(), 'user_id' => $token->getUser()?->getId()];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function createClient(Request $request, ScopeRegistry $scopes, McpClientRepository $clients): ?array
    {
        $name        = $this->name($request);
        $serviceUser = $request->request->getInt('service_user');
        $serviceUser = $serviceUser > 0 ? $this->doctrine->getManager()->find(User::class, $serviceUser) : null;
        $uris        = array_values(array_filter(array_map('trim', preg_split('/\s+/', (string) $request->request->get('redirect_uris')) ?: [])));
        // A client either sends people to a page of its own or works alone as a service user.
        if (null === $name || (null === $serviceUser) === ([] === $uris) || [] !== array_filter($uris, fn (string $uri): bool => !$this->isRedirectUri($uri))) {
            return $this->invalid();
        }
        $secret = bin2hex(random_bytes(32));
        $client = new McpClient(bin2hex(random_bytes(16)), $name, $uris, $this->scopes($request, $scopes), McpClient::hashSecret($secret), McpClient::AUTH_BASIC, false, $serviceUser);
        $clients->saveEntity($client);
        $request->getSession()->set(self::SESSION_KEY, ['clientId' => $client->getPublicId(), 'secret' => $secret]);

        return ['client_id' => $client->getPublicId(), 'client_name' => $name, 'service_user' => $serviceUser?->getId()];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function renewSecret(Request $request, McpClientRepository $clients, McpTokenRepository $tokens): ?array
    {
        $client = $clients->find($request->request->getInt('id'));
        if (null === $client || $client->isDynamic()) {
            return $this->invalid();
        }
        $secret = bin2hex(random_bytes(32));
        $client->setSecret($secret);
        $clients->saveEntity($client);
        $tokens->revokeGrant($client, null);
        $request->getSession()->set(self::SESSION_KEY, ['clientId' => $client->getPublicId(), 'secret' => $secret]);

        return ['client_id' => $client->getPublicId()];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function deleteClient(Request $request, McpClientRepository $clients): ?array
    {
        $client = $clients->find($request->request->getInt('id'));
        if (null === $client || $client->isDynamic()) {
            return $this->invalid();
        }
        $details = ['client_id' => $client->getPublicId(), 'client_name' => $client->getName()];
        $clients->deleteEntity($client);

        return $details;
    }

    private function requireUser(): User
    {
        if (null === $this->user || !$this->security->isGranted('mcp:access:use')) {
            $this->throwAccessDenied();
        }

        return $this->user;
    }

    private function invalid(): null
    {
        $this->addFlashMessage('mautic.mcp.flash.invalid', [], FlashBag::LEVEL_ERROR);

        return null;
    }

    private function name(Request $request): ?string
    {
        $name = mb_substr(trim((string) $request->request->get('name')), 0, 191);

        return '' === $name ? null : $name;
    }

    /**
     * @return list<string> the chosen scopes; the default ones are always part of it
     */
    private function scopes(Request $request, ScopeRegistry $registry): array
    {
        $chosen = array_filter($request->request->all('scopes'), 'is_string');

        return array_values(array_filter($registry->names(), static fn (string $scope): bool => $registry->isDefault($scope) || in_array($scope, $chosen, true)));
    }

    private function isRedirectUri(string $uri): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
            return false;
        }

        return 'https' === $parts['scheme'] || ('http' === $parts['scheme'] && in_array($parts['host'], ['localhost', '127.0.0.1'], true));
    }

    /**
     * ChatGPT and Claude on the web can only reach a public https address.
     */
    private function isPublic(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://')
            && str_contains($host, '.')
            && !preg_match('/\.(local|localhost|test|ddev\.site)$/', $host)
            && (false === filter_var($host, FILTER_VALIDATE_IP) || false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));
    }
}
