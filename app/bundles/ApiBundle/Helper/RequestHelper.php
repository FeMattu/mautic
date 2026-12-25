<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Helper;

use Symfony\Component\HttpFoundation\Request;

final class RequestHelper
{
    public static function hasBasicAuth(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->headers->get('Authorization')), 'basic');
    }

    public static function isApiRequest(Request $request): bool
    {
        $requestUrl = $request->getRequestUri();

        // The OAuth 2.1 server used by MCP clients is not part of the Mautic API: it has its own
        // authentication and its error responses must keep the format required by the RFCs.
        if (self::isMcpAuthorizationRequest($request)) {
            return false;
        }

        // Check if /oauth or /api
        $isApiRequest = (str_contains($requestUrl, '/oauth') || str_contains($requestUrl, '/api'));

        if (!defined('MAUTIC_API_REQUEST')) {
            define('MAUTIC_API_REQUEST', $isApiRequest);
        }

        return $isApiRequest;
    }

    private static function isMcpAuthorizationRequest(Request $request): bool
    {
        // The path info is what the router matches, so an API path can never be disguised as one of these.
        return 1 === preg_match('#^(/s)?/oauth2/|^/\.well-known/oauth-#', $request->getPathInfo());
    }
}
