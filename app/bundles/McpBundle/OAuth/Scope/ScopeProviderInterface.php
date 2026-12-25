<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Scope;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by bundles that protect resources with this authorization
 * server (e.g. the MCP server) to declare their scopes. Services
 * implementing it are collected automatically (autoconfigure).
 */
#[AutoconfigureTag(name: 'mautic.mcp.scope_provider')]
interface ScopeProviderInterface
{
    /**
     * @return iterable<ScopeDefinition>
     */
    public function scopes(): iterable;
}
