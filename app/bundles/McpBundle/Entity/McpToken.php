<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\UserBundle\Entity\User;

/**
 * An authorization code, access, refresh or personal token. Tokens are stored
 * as SHA-256 hashes: a copy of the database cannot be used to sign in.
 */
#[ORM\Entity(repositoryClass: McpTokenRepository::class)]
#[ORM\Table(name: 'mcp_tokens')]
#[ORM\Index(name: 'mcp_token_expires', columns: ['expires_at'])]
#[ORM\Index(name: 'mcp_token_type', columns: ['type'])]
class McpToken
{
    public const string TYPE_CODE     = 'code';

    public const string TYPE_ACCESS   = 'access';

    public const string TYPE_REFRESH  = 'refresh';

    public const string TYPE_PERSONAL = 'personal';

    #[ORM\Column(name: 'date_added', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateAdded;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'last_used', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsed = null;

    #[ORM\Column(name: 'last_ip', type: Types::STRING, length: 45, nullable: true)]
    private ?string $lastIp = null;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $id,
        #[ORM\Column(type: Types::STRING, length: 16)]
        private string $type,
        #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'CASCADE')]
        private ?User $user = null,
        #[ORM\ManyToOne(targetEntity: McpClient::class)]
        #[ORM\JoinColumn(name: 'client_id', nullable: true, onDelete: 'CASCADE')]
        private ?McpClient $client = null,
        #[ORM\Column(type: Types::JSON)]
        private array $scopes = [],
        #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
        private ?string $name = null,
    ) {
        $this->dateAdded = new \DateTimeImmutable();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getClient(): ?McpClient
    {
        return $this->client;
    }

    /**
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function getDateAdded(): \DateTimeImmutable
    {
        return $this->dateAdded;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getLastUsed(): ?\DateTimeImmutable
    {
        return $this->lastUsed;
    }

    public function getLastIp(): ?string
    {
        return $this->lastIp;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function isUsable(): bool
    {
        return null === $this->revokedAt && $this->expiresAt > new \DateTimeImmutable();
    }
}
