<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Scope;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * All scopes this server issues, declared by the scope providers.
 */
class ScopeRegistry
{
    /**
     * @var array<string, ScopeDefinition>|null
     */
    private ?array $scopes = null;

    /**
     * @param iterable<ScopeProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(tag: 'mautic.mcp.scope_provider')]
        private readonly iterable $providers,
    ) {
    }

    /**
     * @return array<string, ScopeDefinition>
     */
    public function all(): array
    {
        if (null !== $this->scopes) {
            return $this->scopes;
        }

        $scopes = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->scopes() as $scope) {
                if (isset($scopes[$scope->name])) {
                    throw new \LogicException(sprintf('OAuth scope "%s" is declared by %s and another scope provider.', $scope->name, $provider::class));
                }
                $scopes[$scope->name] = $scope;
            }
        }

        return $this->scopes = $scopes;
    }

    public function has(string $name): bool
    {
        return isset($this->all()[$name]);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    /**
     * @return list<string> scopes granted when none are requested
     */
    public function defaults(): array
    {
        return array_keys(array_filter($this->all(), fn (ScopeDefinition $s): bool => $s->default));
    }

    public function isDefault(string $name): bool
    {
        return $this->all()[$name]->default ?? false;
    }

    public function isOptIn(string $name): bool
    {
        return $this->all()[$name]->optIn ?? false;
    }

    public function group(string $name): string
    {
        return $this->all()[$name]->group ?? '';
    }

    public function description(string $name): string
    {
        return $this->all()[$name]->description ?? '';
    }
}
