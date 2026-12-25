<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use Mautic\McpBundle\OAuth\Scope\ScopeDefinition;
use Mautic\McpBundle\OAuth\Scope\ScopeProviderInterface;

/**
 * The OAuth scopes of the tools for Mautic itself. Descriptions and groups are translation keys.
 */
final class McpScopes implements ScopeProviderInterface
{
    public const string READ           = 'mcp:read';

    public const string WRITE          = 'mcp:write';

    public const string CONTACTS_WRITE = 'mcp:contacts:write';

    public const string EMAILS_SEND    = 'mcp:emails:send';

    public const string EMAILS_PUBLISH = 'mcp:emails:publish';

    public const string EMAILS_DELETE  = 'mcp:emails:delete';

    public const string CAMPAIGNS_LIVE = 'mcp:campaigns:live';

    public const string GROUP_READ = 'mautic.mcp.scope_group.read';

    public const string GROUP_EDIT = 'mautic.mcp.scope_group.edit';

    public const string GROUP_LIVE = 'mautic.mcp.scope_group.live';

    public function scopes(): iterable
    {
        yield new ScopeDefinition(self::READ, 'mautic.mcp.scope.read', default: true, group: self::GROUP_READ);
        yield new ScopeDefinition(self::WRITE, 'mautic.mcp.scope.write', group: self::GROUP_EDIT);
        yield new ScopeDefinition(self::CONTACTS_WRITE, 'mautic.mcp.scope.contacts_write', optIn: true, group: self::GROUP_EDIT);
        yield new ScopeDefinition(self::EMAILS_SEND, 'mautic.mcp.scope.emails_send', optIn: true, group: self::GROUP_LIVE);
        yield new ScopeDefinition(self::EMAILS_PUBLISH, 'mautic.mcp.scope.emails_publish', optIn: true, group: self::GROUP_LIVE);
        yield new ScopeDefinition(self::EMAILS_DELETE, 'mautic.mcp.scope.emails_delete', optIn: true, group: self::GROUP_LIVE);
        yield new ScopeDefinition(self::CAMPAIGNS_LIVE, 'mautic.mcp.scope.campaigns_live', optIn: true, group: self::GROUP_LIVE);
    }
}
