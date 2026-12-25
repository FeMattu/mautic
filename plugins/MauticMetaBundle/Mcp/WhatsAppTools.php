<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMetaBundle\Mcp;

use Mautic\McpBundle\Service\McpUserContext;
use MauticPlugin\MauticMetaBundle\Domain\ConsentStatus;
use MauticPlugin\MauticMetaBundle\Entity\MetaContactIdentity;
use MauticPlugin\MauticMetaBundle\Entity\MetaContactIdentityRepository;
use MauticPlugin\MauticMetaBundle\Entity\WhatsAppTemplate;
use MauticPlugin\MauticMetaBundle\Entity\WhatsAppTemplateRepository;
use MauticPlugin\MauticMetaBundle\Infrastructure\MetaGraphApiException;
use MauticPlugin\MauticMetaBundle\Mcp\Application\MetaService;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * WhatsApp for MCP clients. Permissions, consent, Do Not Contact and sending
 * limits are the same as in the WhatsApp pages; messages go through the queue.
 */
class WhatsAppTools
{
    public function __construct(
        private readonly McpUserContext $auth,
        private readonly MetaService $meta,
        private readonly MetaContactIdentityRepository $identities,
        private readonly WhatsAppTemplateRepository $templates,
    ) {
    }

    /**
     * The connected WhatsApp business accounts and phone numbers. Other tools need their ids.
     *
     * @return array<string, mixed>
     */
    public function accounts(RequestContext $context): array
    {
        return $this->call($context, fn (): array => [
            'connections' => $this->meta->read('connections', null, 1, 100)['items'],
            'accounts'    => array_values(array_filter(
                $this->meta->read('assets', null, 1, 100)['items'],
                static fn (array $asset): bool => str_starts_with((string) $asset['type'], 'whatsapp')
            )),
        ]);
    }

    /**
     * WhatsApp message templates with their approval status. Only APPROVED ones can be sent.
     *
     * @return array<string, mixed>
     */
    public function templates(RequestContext $context, #[Schema(minimum: 1)] int $page = 1, #[Schema(minimum: 1, maximum: 100)] int $limit = 50): array
    {
        return $this->call($context, fn (): array => $this->meta->read('templates', null, $page, $limit));
    }

    /**
     * WhatsApp numbers of contacts with their consent (opted_in, opted_out or unknown).
     *
     * @param list<int> $contactIds Only these Mautic contacts
     *
     * @return array<string, mixed>
     */
    public function contacts(RequestContext $context, array $contactIds = [], #[Schema(minimum: 1)] int $page = 1, #[Schema(minimum: 1, maximum: 100)] int $limit = 50): array
    {
        return $this->call($context, fn (): array => $this->meta->read('identities', null, $page, $limit, $contactIds));
    }

    /**
     * WhatsApp messages sent and received, newest first, with their delivery status.
     *
     * @return array<string, mixed>
     */
    public function messages(RequestContext $context, #[Schema(minimum: 1)] int $page = 1, #[Schema(minimum: 1, maximum: 100)] int $limit = 50): array
    {
        return $this->call($context, fn (): array => $this->meta->read('messages', null, $page, $limit));
    }

    /**
     * Messages waiting to be sent, and those that failed with the reason.
     *
     * @return array<string, mixed>
     */
    public function queue(RequestContext $context, #[Schema(minimum: 1)] int $page = 1, #[Schema(minimum: 1, maximum: 100)] int $limit = 50): array
    {
        return $this->call($context, fn (): array => $this->meta->read('queue', null, $page, $limit));
    }

    /**
     * Load the current templates and their approval status from Meta.
     *
     * @param int $businessAccountId Id of the WhatsApp business account from whatsapp_accounts
     *
     * @return array<string, mixed>
     */
    public function syncTemplates(RequestContext $context, int $businessAccountId): array
    {
        return $this->call($context, fn (): array => $this->meta->manage('sync_templates', $businessAccountId, [], true), 'sync_templates', $businessAccountId);
    }

    /**
     * Submit a new template to Meta for approval. It can be sent once Meta has approved it.
     *
     * @param int                        $businessAccountId Id of the WhatsApp business account from whatsapp_accounts
     * @param string                     $name              Lower case letters, digits and underscores
     * @param string                     $language          e.g. it or en_US
     * @param list<array<string, mixed>> $components        As in Meta's API, e.g. [{"type": "BODY", "text": "Hello {{1}}", "example": {"body_text": [["Anna"]]}}]
     *
     * @return array<string, mixed>
     */
    public function createTemplate(RequestContext $context, int $businessAccountId, #[Schema(pattern: '^[a-z0-9_]{1,512}$')] string $name, string $language, #[Schema(enum: ['MARKETING', 'UTILITY', 'AUTHENTICATION'])] string $category, array $components): array
    {
        return $this->call($context, fn (): array => $this->meta->manage('create_template', null, compact('businessAccountId', 'name', 'language', 'category', 'components'), true), 'create_template', $businessAccountId);
    }

    /**
     * Record that a person does not want WhatsApp messages any more. Consent can only be given back by the person or, in Mautic, by a user.
     *
     * @param int $identityId Id from list_whatsapp_contacts
     *
     * @return array<string, mixed>
     */
    public function optOut(RequestContext $context, int $identityId): array
    {
        return $this->call($context, fn (): array => $this->meta->manage('set_consent', $identityId, ['status' => ConsentStatus::OptedOut->value], true), 'opt_out', $identityId);
    }

    /**
     * Queue an approved template for one contact who opted in to WhatsApp. Call with dryRun first, show the user recipient and text, and send only after they confirm.
     *
     * @param int                        $identityId Recipient: id from list_whatsapp_contacts
     * @param int                        $templateId Id from list_whatsapp_templates
     * @param list<array<string, mixed>> $components Values for the placeholders as in Meta's API, e.g. [{"type": "body", "parameters": [{"type": "text", "text": "Anna"}]}]
     *
     * @return array<string, mixed>
     */
    public function sendTemplate(RequestContext $context, int $identityId, int $templateId, array $components = [], bool $dryRun = false): array
    {
        return $this->call($context, function () use ($identityId, $templateId, $components, $dryRun): array {
            $this->meta->read('messages', null, 1, 1);
            $template = $this->templates->find($templateId);
            if (!$template instanceof WhatsAppTemplate) {
                throw new ToolCallException(sprintf('WhatsApp template %d not found.', $templateId));
            }
            if ('APPROVED' !== strtoupper($template->getStatus())) {
                throw new ToolCallException('Meta has not approved this template.');
            }
            $identity = $this->identity($identityId);
            if (ConsentStatus::OptedIn !== $identity->getConsentStatus()) {
                throw new ToolCallException('This person has not agreed to WhatsApp messages. Templates are only sent to contacts who opted in.');
            }

            return $this->queueMessage($identity, 'template', ['name' => $template->getName(), 'language' => $template->getLanguage(), 'components' => $components], $dryRun, ['template' => $template->getName(), 'content' => $template->getComponents()]);
        }, $dryRun ? null : 'send_template', $identityId);
    }

    /**
     * Queue a free text reply to a person who wrote on WhatsApp in the last 24 hours. Call with dryRun first, show the user the text, and send only after they confirm.
     *
     * @param int $identityId Recipient: id from list_whatsapp_contacts
     *
     * @return array<string, mixed>
     */
    public function reply(RequestContext $context, int $identityId, #[Schema(minLength: 1, maxLength: 4096)] string $text, bool $dryRun = false): array
    {
        return $this->call($context, function () use ($identityId, $text, $dryRun): array {
            $this->meta->read('messages', null, 1, 1);
            $identity = $this->identity($identityId);
            $last     = $identity->getLastInteractionAt();
            if (null === $last || $last < new \DateTimeImmutable('-24 hours')) {
                throw new ToolCallException('The person has not written in the last 24 hours. WhatsApp only allows an approved template now (send_whatsapp_template).');
            }

            return $this->queueMessage($identity, 'text', ['text' => $text], $dryRun, ['text' => $text]);
        }, $dryRun ? null : 'reply', $identityId);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private function queueMessage(MetaContactIdentity $identity, string $action, array $data, bool $dryRun, array $preview): array
    {
        if (ConsentStatus::OptedOut === $identity->getConsentStatus()) {
            throw new ToolCallException('This person does not want WhatsApp messages.');
        }
        $preview = ['recipient' => '+'.ltrim($identity->getExternalId(), '+'), 'contact_id' => $identity->getContact()?->getId()] + $preview;
        if ($dryRun) {
            return ['dry_run' => true, 'message' => 'Dry run, nothing sent.'] + $preview;
        }

        return $this->meta->send('whatsapp', $action, (int) $identity->getAsset()->getId(), $identity->getExternalId(), $data, $identity->getContact()?->getId(), true, 3) + $preview;
    }

    private function identity(int $id): MetaContactIdentity
    {
        $identity = $this->identities->find($id);
        if (!$identity instanceof MetaContactIdentity) {
            throw new ToolCallException(sprintf('WhatsApp contact %d not found.', $id));
        }

        return $identity;
    }

    /**
     * Signs the user in for the permission checks and turns refusals into messages for the assistant.
     *
     * @param callable(): array<string, mixed> $call
     *
     * @return array<string, mixed>
     */
    private function call(RequestContext $context, callable $call, ?string $audit = null, int $id = 0): array
    {
        $this->auth->user($context);
        try {
            $result = $call();
        } catch (HttpExceptionInterface|AccessDeniedException|MetaGraphApiException|\DomainException|\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), previous: $e);
        }
        if (null !== $audit) {
            $this->auth->audit('whatsapp', $id, $audit);
        }

        return $result;
    }
}
