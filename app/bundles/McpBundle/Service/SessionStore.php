<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Service;

use Mautic\McpBundle\Entity\McpSessionRepository;
use Mcp\Exception\SessionStoreException;
use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

final readonly class SessionStore implements SessionStoreInterface
{
    private const int TTL = 3600;

    public function __construct(
        private McpSessionRepository $sessions
    )
    {
    }

    public function exists(Uuid $id): bool
    {
        try {
            return null !== $this->sessions->load((string) $id);
        } catch (\Throwable $e) {
            throw new SessionStoreException('Session store is unavailable.', previous: $e);
        }
    }

    public function read(Uuid $id): string|false
    {
        return $this->sessions->load((string) $id) ?? false;
    }

    public function write(Uuid $id, string $data): bool
    {
        $this->sessions->save((string) $id, $data, self::TTL);

        return true;
    }

    public function destroy(Uuid $id): bool
    {
        $this->sessions->remove((string) $id);

        return true;
    }

    public function gc(): array
    {
        $this->sessions->removeExpired();

        return [];
    }
}
