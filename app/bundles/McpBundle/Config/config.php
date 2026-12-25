<?php

declare(strict_types=1);

use Mautic\McpBundle\Controller\AuthorizeController;
use Mautic\McpBundle\Controller\ManageController;
use Mautic\McpBundle\Controller\McpController;
use Mautic\McpBundle\Controller\OAuthController;

return [
    'routes' => [
        'public' => [
            'mautic_mcp_endpoint' => [
                'path'       => '/mcp',
                'controller' => McpController::class.'::mcpAction',
                'method'     => 'GET|POST|DELETE|OPTIONS',
            ],
            // RFC 9728: both the plain and the path-inserted location.
            'mautic_mcp_resource_metadata' => [
                'path'       => '/.well-known/oauth-protected-resource',
                'controller' => McpController::class.'::resourceMetadataAction',
                'method'     => 'GET|OPTIONS',
            ],
            'mautic_mcp_resource_metadata_path' => [
                'path'       => '/.well-known/oauth-protected-resource/mcp',
                'controller' => McpController::class.'::resourceMetadataAction',
                'method'     => 'GET|OPTIONS',
            ],
            'mautic_mcp_oauth_metadata' => [
                'path'       => '/.well-known/oauth-authorization-server',
                'controller' => OAuthController::class.'::metadataAction',
                'method'     => 'GET|OPTIONS',
            ],
            'mautic_mcp_oauth_jwks' => [
                'path'       => '/oauth2/jwks.json',
                'controller' => OAuthController::class.'::jwksAction',
                'method'     => 'GET',
            ],
            'mautic_mcp_oauth_register' => [
                'path'       => '/oauth2/register',
                'controller' => OAuthController::class.'::registerAction',
                'method'     => 'POST|OPTIONS',
            ],
            'mautic_mcp_oauth_token' => [
                'path'       => '/oauth2/token',
                'controller' => OAuthController::class.'::tokenAction',
                'method'     => 'POST|OPTIONS',
            ],
            'mautic_mcp_oauth_revoke' => [
                'path'       => '/oauth2/revoke',
                'controller' => OAuthController::class.'::revokeAction',
                'method'     => 'POST|OPTIONS',
            ],
        ],
        // Under /s/: Mautic's login (password or SSO) protects these pages.
        'main' => [
            'mautic_mcp_oauth_authorize' => [
                'path'       => '/oauth2/authorize',
                'controller' => AuthorizeController::class.'::authorizeAction',
                'method'     => 'GET|POST',
            ],
            'mautic_mcp_index' => [
                'path'       => '/mcp',
                'controller' => ManageController::class.'::indexAction',
                'method'     => 'GET',
            ],
            'mautic_mcp_action' => [
                'path'       => '/mcp/{operation}',
                'controller' => ManageController::class.'::operationAction',
                'method'     => 'POST',
            ],
        ],
    ],

    'menu' => [
        'admin' => [
            'items' => [
                'mautic.mcp.menu.index' => [
                    'route'     => 'mautic_mcp_index',
                    'access'    => 'mcp:access:use',
                    'parent'    => 'mautic.core.integrations',
                    'iconClass' => 'ri-robot-2-line',
                    'priority'  => 16,
                ],
            ],
        ],
    ],

    'parameters' => [
        'mcp_enabled'                 => false,
        // Maximum number of items a list tool returns.
        'mcp_page_limit'              => 50,
        // Allow changes to RUNNING (published) campaigns at all. The token additionally needs mcp:campaigns:live.
        'mcp_live_campaign_edits'     => true,
        // RSA private key (PEM) that signs access tokens; its public half is published at /oauth2/jwks.json.
        'mcp_oauth_private_key'       => '',
        // Secret that encrypts authorization codes and refresh tokens.
        'mcp_oauth_encryption_key'    => '',
        // Dynamic client registration (RFC 7591), used by ChatGPT and Claude to connect with just the URL.
        'mcp_oauth_registration'      => true,
        // Hosts that dynamically registered clients may redirect to.
        'mcp_oauth_redirect_hosts'    => ['claude.ai', 'claude.com', 'chatgpt.com', 'localhost', '127.0.0.1'],
        'mcp_oauth_access_ttl'        => 3600,
        'mcp_oauth_refresh_ttl'       => 2592000,
        // Requests per minute and token; registrations per hour, token requests and failed logins per minute and IP.
        'mcp_rate_limit_requests'     => 300,
        'mcp_rate_limit_registration' => 20,
        'mcp_rate_limit_token'        => 60,
        'mcp_rate_limit_failures'     => 30,
    ],
];
