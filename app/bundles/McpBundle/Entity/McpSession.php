<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * State of an MCP connection, kept in the database so it works with several web servers.
 */
#[ORM\Entity(repositoryClass: McpSessionRepository::class)]
#[ORM\Table(name: 'mcp_sessions')]
#[ORM\Index(name: 'mcp_session_expires', columns: ['expires_at'])]
class McpSession
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 36)]
        private string $id,
        #[ORM\Column(type: Types::TEXT, length: 16777215)]
        private string $data,
        #[ORM\Column(name: 'expires_at', type: Types::INTEGER, options: ['unsigned' => true])]
        private int $expiresAt,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getExpiresAt(): int
    {
        return $this->expiresAt;
    }
}
