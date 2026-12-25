<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Security;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

final readonly class RateLimiter
{
    public function __construct(
        private CoreParametersHelper $parameters,
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return int|null seconds to wait, or null if the client may register
     */
    public function registration(Request $request): ?int
    {
        return $this->wait($this->consume('registration', 20, '1 hour', (string) $request->getClientIp()));
    }

    /**
     * @return int|null seconds to wait, or null if the request may go on
     */
    public function token(Request $request): ?int
    {
        return $this->wait($this->consume('token', 60, '1 minute', (string) $request->getClientIp()));
    }

    /**
     * @return int|null seconds to wait, or null if the request may go on
     */
    public function mcp(Request $request): ?int
    {
        $failures = $this->consume('failures', 30, '1 minute', (string) $request->getClientIp(), 0);
        if ($failures->getRemainingTokens() < 1) {
            return max(1, $failures->getRetryAfter()->getTimestamp() - time());
        }

        // Spelling the header differently must not give a new allowance.
        $token = trim((string) preg_replace('/^\s*bearer\s+/i', '', (string) $request->headers->get('Authorization')));

        return $this->wait($this->consume('requests', 300, '1 minute', hash('sha256', '' === $token ? (string) $request->getClientIp() : $token)));
    }

    /**
     * Counts a request with a wrong token, against guessing.
     */
    public function failed(Request $request): void
    {
        $this->consume('failures', 30, '1 minute', (string) $request->getClientIp());
    }

    private function consume(string $name, int $default, string $interval, string $key, int $tokens = 1): RateLimit
    {
        $limit = max(1, (int) $this->parameters->get('mcp_rate_limit_'.$name, $default));

        return (new RateLimiterFactory(
            ['id' => 'mcp_'.$name, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval],
            new CacheStorage($this->cache)
        ))->create($key)->consume($tokens);
    }

    private function wait(RateLimit $limit): ?int
    {
        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - time());
    }
}
