<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<McpClient>
 */
class McpClientRepository extends CommonRepository
{
    public function findByPublicId(string $publicId): ?McpClient
    {
        return $this->findOneBy(['publicId' => $publicId]);
    }

    /**
     * @return list<McpClient>
     */
    public function findManual(): array
    {
        return $this->findBy(['dynamic' => false], ['name' => 'ASC']);
    }

    /**
     * Registration is open, so clients that never got a token are removed after a day.
     */
    public function purgeUnused(): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(McpClient::class, 'c')
            ->where('c.dynamic = true AND c.lastUsed IS NULL AND c.dateAdded < :limit')
            ->setParameter('limit', new \DateTimeImmutable('-1 day'), 'datetime_immutable')
            ->getQuery()
            ->execute();
    }

    public function touch(string $publicId): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(McpClient::class, 'c')
            ->set('c.lastUsed', ':now')
            ->where('c.publicId = :id')
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable')
            ->setParameter('id', $publicId)
            ->getQuery()
            ->execute();
    }
}
