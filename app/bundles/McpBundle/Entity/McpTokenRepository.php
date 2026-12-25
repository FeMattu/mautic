<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\UserBundle\Entity\User;

/**
 * @extends CommonRepository<McpToken>
 */
class McpTokenRepository extends CommonRepository
{
    /**
     * The row as it is in the database now, not a copy loaded earlier in the request.
     */
    public function findFresh(string $id): ?McpToken
    {
        $token = $this->find($id);
        if (null !== $token) {
            $this->getEntityManager()->refresh($token);
        }

        return $token;
    }

    public function add(McpToken $token): void
    {
        $this->getEntityManager()->persist($token);
        $this->getEntityManager()->flush();
    }

    /**
     * @return bool false if the token was revoked already; of two requests at the same time only one gets true
     */
    public function revoke(string $id): bool
    {
        return 0 < $this->revokeQuery()->andWhere('t.id = :id')->setParameter('id', $id)->getQuery()->execute();
    }

    /**
     * Ends everything a user allowed a client to do: codes, access and refresh tokens.
     */
    public function revokeGrant(McpClient $client, ?User $user): void
    {
        $query = $this->revokeQuery()->andWhere('t.client = :client')->setParameter('client', $client);
        if (null !== $user) {
            $query->andWhere('t.user = :user')->setParameter('user', $user);
        }
        $query->getQuery()->execute();
    }

    public function revokeAll(): void
    {
        $this->revokeQuery()->getQuery()->execute();
    }

    /**
     * Records the last use, at most once a minute per token.
     */
    public function touch(McpToken $token, ?string $ip): void
    {
        $now = new \DateTimeImmutable();
        if (null !== $token->getLastUsed() && $token->getLastUsed() > $now->modify('-1 minute') && $token->getLastIp() === $ip) {
            return;
        }
        $this->getEntityManager()->createQueryBuilder()
            ->update(McpToken::class, 't')
            ->set('t.lastUsed', ':now')
            ->set('t.lastIp', ':ip')
            ->where('t.id = :id')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('ip', $ip)
            ->setParameter('id', $token->getId())
            ->getQuery()
            ->execute();
    }

    public function purgeExpired(): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(McpToken::class, 't')
            ->where('t.expiresAt < :limit')
            ->setParameter('limit', new \DateTimeImmutable('-7 days'), 'datetime_immutable')
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<McpToken>
     */
    public function findPersonal(User $user): array
    {
        return $this->findBy(['type' => McpToken::TYPE_PERSONAL, 'user' => $user, 'revokedAt' => null], ['dateAdded' => 'DESC']);
    }

    /**
     * The applications with a live access or refresh token, one entry per client and user.
     *
     * @return list<McpToken>
     */
    public function findConnected(?User $user): array
    {
        $query = $this->createQueryBuilder('t')
            ->addSelect('c', 'u')
            ->join('t.client', 'c')
            ->join('t.user', 'u')
            ->where('t.type IN (:types) AND t.revokedAt IS NULL AND t.expiresAt > :now')
            ->setParameter('types', [McpToken::TYPE_ACCESS, McpToken::TYPE_REFRESH])
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable')
            ->orderBy('t.dateAdded', 'DESC');
        if (null !== $user) {
            $query->andWhere('t.user = :user')->setParameter('user', $user);
        }

        $connected = [];
        foreach ($query->getQuery()->getResult() as $token) {
            $connected[$token->getClient()->getId().':'.$token->getUser()->getId()] ??= $token;
        }

        return array_values($connected);
    }

    private function revokeQuery(): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->update(McpToken::class, 't')
            ->set('t.revokedAt', ':now')
            ->where('t.revokedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable');
    }
}
