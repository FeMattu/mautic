<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * Plain SQL instead of the entity manager: a tool that fails may have closed it,
 * and the session still has to be saved.
 *
 * @extends CommonRepository<McpSession>
 */
class McpSessionRepository extends CommonRepository
{
    public function load(string $id): ?string
    {
        $data = $this->getEntityManager()->getConnection()->fetchOne(
            sprintf('SELECT data FROM %s WHERE id = ? AND expires_at > ?', $this->getTableName()),
            [$id, time()]
        );

        return false === $data ? null : (string) $data;
    }

    public function save(string $id, string $data, int $ttl): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            sprintf('INSERT INTO %s (id, data, expires_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), expires_at = VALUES(expires_at)', $this->getTableName()),
            [$id, $data, time() + $ttl]
        );
    }

    public function remove(string $id): void
    {
        $this->getEntityManager()->getConnection()->delete($this->getTableName(), ['id' => $id]);
    }

    public function removeExpired(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(sprintf('DELETE FROM %s WHERE expires_at <= ?', $this->getTableName()), [time()]);
    }
}
