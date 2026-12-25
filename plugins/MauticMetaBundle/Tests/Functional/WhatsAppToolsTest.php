<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMetaBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\McpBundle\Security\PersonalTokenFactory;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MauticMetaBundle\Domain\AssetType;
use MauticPlugin\MauticMetaBundle\Domain\ConsentStatus;
use MauticPlugin\MauticMetaBundle\Entity\MetaAsset;
use MauticPlugin\MauticMetaBundle\Entity\MetaConnection;
use MauticPlugin\MauticMetaBundle\Entity\MetaContactIdentity;
use MauticPlugin\MauticMetaBundle\Entity\MetaOutboundJob;
use MauticPlugin\MauticMetaBundle\Entity\WhatsAppTemplate;

/**
 * Sending WhatsApp messages through the MCP server.
 */
final class WhatsAppToolsTest extends MauticMysqlTestCase
{
    private string $token;

    private WhatsAppTemplate $template;

    protected function setUp(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        \assert(false !== $key);
        openssl_pkey_export($key, $pem);
        $this->configParams['site_url']                 = 'https://localhost';
        $this->configParams['mcp_enabled']              = true;
        $this->configParams['mcp_oauth_private_key']    = $pem;
        $this->configParams['mcp_oauth_encryption_key'] = bin2hex(random_bytes(32));
        parent::setUp();

        $admin = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        \assert($admin instanceof User);
        $this->token = self::getContainer()->get(PersonalTokenFactory::class)->create($admin, 'Test', ['mcp:read', 'mcp:whatsapp:read', 'mcp:whatsapp:send'], 30);
    }

    public function testTemplateIsQueuedOnlyAfterTheDryRunAndForAPersonWhoAgreed(): void
    {
        $identity  = $this->identity(ConsentStatus::OptedIn);
        $arguments = ['identityId' => $identity->getId(), 'templateId' => $this->template->getId()];

        self::assertStringContainsString('+393331234567', $this->call('send_whatsapp_template', $arguments + ['dryRun' => true]));
        self::assertSame(0, $this->queued());

        $this->call('send_whatsapp_template', $arguments);
        self::assertSame(1, $this->queued());
    }

    public function testTemplateIsNotSentWithoutConsent(): void
    {
        $identity = $this->identity(ConsentStatus::Unknown);

        self::assertStringContainsString('has not agreed', $this->call('send_whatsapp_template', ['identityId' => $identity->getId(), 'templateId' => $this->template->getId()]));
        self::assertSame(0, $this->queued());
    }

    public function testReplyNeedsAMessageFromTheLast24Hours(): void
    {
        $identity = $this->identity(ConsentStatus::Unknown)->setLastInteractionAt(new \DateTimeImmutable('-25 hours'));
        $this->em->flush();
        $this->call('reply_whatsapp', ['identityId' => $identity->getId(), 'text' => 'Buongiorno']);
        self::assertSame(0, $this->queued());

        $identity = $this->em->find(MetaContactIdentity::class, $identity->getId());
        self::assertInstanceOf(MetaContactIdentity::class, $identity);
        $identity->setLastInteractionAt(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();
        $this->call('reply_whatsapp', ['identityId' => $identity->getId(), 'text' => 'Buongiorno']);
        self::assertSame(1, $this->queued());
    }

    private function queued(): int
    {
        return $this->em->getRepository(MetaOutboundJob::class)->count([]);
    }

    private function identity(ConsentStatus $consent): MetaContactIdentity
    {
        $connection     = (new MetaConnection())->setName('Test')->setAppId('1122334455')->setStatus('active')->setIsPublished(true);
        $account        = (new MetaAsset())->setName('Account')->setExternalId('waba')->setConnection($connection)->setType(AssetType::WhatsAppBusinessAccount);
        $phone          = (new MetaAsset())->setName('Phone')->setExternalId('phone')->setConnection($connection)->setType(AssetType::WhatsAppPhoneNumber)->setStatus('active')->setIsPublished(true)->setSettings(['waba_id' => 'waba']);
        $this->template = (new WhatsAppTemplate())->setBusinessAccount($account)->setName('welcome')->setLanguage('it')->setCategory('UTILITY')->setStatus('APPROVED')->setComponents([['type' => 'BODY', 'text' => 'Ciao']]);
        $identity       = (new MetaContactIdentity())->setAsset($phone)->setExternalId('393331234567')->setConsentStatus($consent);
        foreach ([$connection, $account, $phone, $this->template, $identity] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $identity;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(string $tool, array $arguments): string
    {
        $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']], null);
        $this->mcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $this->client->getResponse()->headers->get('Mcp-Session-Id'));
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function mcp(string $method, array $parameters, ?string $session): void
    {
        $this->client->request('POST', '/mcp', server: array_filter([
            'HTTP_AUTHORIZATION'  => 'Bearer '.$this->token,
            'CONTENT_TYPE'        => 'application/json',
            'HTTP_ACCEPT'         => 'application/json, text/event-stream',
            'HTTP_MCP_SESSION_ID' => $session,
        ]), content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], JSON_THROW_ON_ERROR));
    }
}
