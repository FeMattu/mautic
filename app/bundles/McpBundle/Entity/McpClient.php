<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\UserBundle\Entity\User;

/**
 * An OAuth 2.1 client of the MCP server. Only the hash of a client secret is stored.
 */
#[ORM\Entity(repositoryClass: McpClientRepository::class)]
#[ORM\Table(name: 'mcp_clients')]
#[ORM\UniqueConstraint(name: 'mcp_client_public_id', columns: ['public_id'])]
class McpClient
{
    public const string AUTH_NONE  = 'none';

    public const string AUTH_BASIC = 'client_secret_basic';

    public const string AUTH_POST  = 'client_secret_post';

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(name: 'date_added', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateAdded;

    #[ORM\Column(name: 'last_used', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsed = null;

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes          Scopes the client may ask for; empty: all
     * @param User|null    $serviceUser     Set for the client credentials grant: the user the client acts as
     */
    public function __construct(
        #[ORM\Column(name: 'public_id', type: Types::STRING, length: 64)]
        private string $publicId,
        #[ORM\Column(type: Types::STRING, length: 191)]
        private string $name,
        #[ORM\Column(name: 'redirect_uris', type: Types::JSON)]
        private array $redirectUris = [],
        #[ORM\Column(type: Types::JSON)]
        private array $scopes = [],
        #[ORM\Column(name: 'secret_hash', type: Types::STRING, length: 64, nullable: true)]
        private ?string $secretHash = null,
        #[ORM\Column(name: 'auth_method', type: Types::STRING, length: 32)]
        private string $authMethod = self::AUTH_NONE,
        #[ORM\Column(name: 'is_dynamic', type: Types::BOOLEAN)]
        private bool $dynamic = false,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'service_user_id', nullable: true, onDelete: 'CASCADE')]
        private ?User $serviceUser = null,
    ) {
        $this->dateAdded = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    /**
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function isConfidential(): bool
    {
        return null !== $this->secretHash;
    }

    public function getAuthMethod(): string
    {
        return $this->authMethod;
    }

    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    public function getServiceUser(): ?User
    {
        return $this->serviceUser;
    }

    public function getDateAdded(): \DateTimeImmutable
    {
        return $this->dateAdded;
    }

    public function getLastUsed(): ?\DateTimeImmutable
    {
        return $this->lastUsed;
    }

    public function setSecret(string $secret): void
    {
        $this->secretHash = self::hashSecret($secret);
    }

    public function verifySecret(string $secret): bool
    {
        return null !== $this->secretHash && hash_equals($this->secretHash, self::hashSecret($secret));
    }

    /**
     * Secrets are 256 random bits, so a plain hash cannot be brute-forced.
     */
    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
