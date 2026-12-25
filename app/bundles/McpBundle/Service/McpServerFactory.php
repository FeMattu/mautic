<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use GuzzleHttp\Psr7\HttpFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\McpBundle\OAuth\Scope\ScopeRegistry;
use Mautic\McpBundle\OAuth\Service\Settings;
use Mautic\McpBundle\Security\TokenValidator;
use Mcp\Server;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Wires the MCP PHP SDK to Mautic: the tools of all providers, sessions and bearer token validation.
 */
class McpServerFactory
{
    /**
     * @param iterable<ToolProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(tag: 'mautic.mcp.tool_provider')]
        private readonly iterable $providers,
        private readonly Settings $settings,
        private readonly ScopeRegistry $scopes,
        private readonly TokenValidator $validator,
        private readonly SessionStore $sessions,
        private readonly AppVersion $version,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->settings->isConfigured();
    }

    /**
     * @return list<string> the scopes for normal use, without those a user has to tick
     */
    public function regularScopes(): array
    {
        return array_values(array_filter($this->scopes->names(), fn (string $scope): bool => !$this->scopes->isOptIn($scope)));
    }

    public function resourceMetadata(): ProtectedResourceMetadata
    {
        return new ProtectedResourceMetadata(
            resource: $this->settings->resource(),
            authorizationServers: [$this->settings->issuer()],
            scopesSupported: $this->scopes->names(),
            resourceName: 'Mautic',
        );
    }

    public function transport(ServerRequestInterface $request): StreamableHttpTransport
    {
        $factory  = new HttpFactory();
        $metadata = $this->resourceMetadata();
        $required = [];
        foreach ($this->tools() as $tool) {
            $required[$tool->name] = [$tool->scope];
        }

        return new StreamableHttpTransport(
            $request,
            $factory,
            $factory,
            $this->logger,
            [
                new CorsMiddleware(),
                // Browsers never send bearer tokens on their own, so any Origin may call; the Host must be this instance.
                new DnsRebindingProtectionMiddleware([(string) parse_url($this->settings->issuer(), PHP_URL_HOST)], ['*'], $factory, $factory),
                new ProtectedResourceMetadataMiddleware($metadata),
                new AuthorizationMiddleware($this->validator, $metadata, new ScopePolicy(default: [McpScopes::READ], tools: $required), $factory, $factory),
            ],
        );
    }

    public function server(): Server
    {
        $builder = Server::builder()
            ->setServerInfo('Mautic', $this->version->getVersion(), 'Mautic marketing automation', websiteUrl: $this->settings->issuer(), title: 'Mautic')
            // One page for all tools: not every client follows nextCursor.
            ->setPaginationLimit(200)
            ->setInstructions($this->instructions())
            ->setLogger($this->logger)
            ->setSession($this->sessions);
        foreach ($this->tools() as $tool) {
            $builder->addTool($tool->handler, $tool->name, $tool->title, null, $tool->annotations);
        }

        return $builder->build();
    }

    /**
     * @return iterable<McpTool>
     */
    private function tools(): iterable
    {
        foreach ($this->providers as $provider) {
            yield from $provider->tools();
        }
    }

    private function instructions(): string
    {
        $instructions = [];
        foreach ($this->providers as $provider) {
            $instructions[] = $provider->instructions();
        }

        return implode("\n", array_filter($instructions));
    }
}
