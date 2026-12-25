<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Adds tools to the MCP server. Services that implement it, in Mautic or in a
 * plugin, are found automatically.
 */
#[AutoconfigureTag(name: 'mautic.mcp.tool_provider')]
interface ToolProviderInterface
{
    /**
     * @return iterable<McpTool>
     */
    public function tools(): iterable;

    /**
     * One or two sentences for the assistant about when to use these tools, or an empty string.
     */
    public function instructions(): string;
}
