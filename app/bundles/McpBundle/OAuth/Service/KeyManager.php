<?php

declare(strict_types=1);

namespace Mautic\McpBundle\OAuth\Service;

use Mautic\CoreBundle\Configurator\Configurator;
use Mautic\CoreBundle\Helper\CacheHelper;
use Mautic\McpBundle\Entity\McpTokenRepository;

/**
 * Creates the signing and encryption keys of this instance and stores them in its configuration.
 */
final readonly class KeyManager
{
    public function __construct(
        private Configurator $configurator,
        private CacheHelper $cacheHelper,
        private Settings $settings,
        private McpTokenRepository $tokens,
    ) {
    }

    public function enable(): void
    {
        $this->write(['mcp_enabled' => true] + ($this->settings->hasKeys() ? [] : $this->newKeys()));
    }

    public function disable(): void
    {
        $this->write(['mcp_enabled' => false]);
    }

    /**
     * New keys end every connection; the tokens are revoked as well.
     */
    public function rotate(): void
    {
        $this->write($this->newKeys());
        $this->tokens->revokeAll();
    }

    /**
     * @return array{mcp_oauth_private_key: string, mcp_oauth_encryption_key: string}
     */
    private function newKeys(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        if (false === $key || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('OpenSSL could not create an RSA key.');
        }

        return [
            'mcp_oauth_private_key'    => trim($pem),
            'mcp_oauth_encryption_key' => bin2hex(random_bytes(32)),
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function write(array $parameters): void
    {
        $this->configurator->mergeParameters($parameters);
        if (!$this->configurator->isFileWritable()) {
            throw new \RuntimeException('The Mautic configuration file is not writable.');
        }
        $this->configurator->write();
        $this->cacheHelper->refreshConfig();
    }
}
