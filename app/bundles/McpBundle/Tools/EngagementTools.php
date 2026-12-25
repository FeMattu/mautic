<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Tools;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact as DoNotContactEntry;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadNote;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\NoteModel;
use Mautic\McpBundle\Service\McpUserContext;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * Actions on a single contact: notes, tags, Do Not Contact and one-to-one emails.
 */
class EngagementTools
{
    public function __construct(
        private readonly McpUserContext $auth,
        private readonly LeadModel $leads,
        private readonly NoteModel $notes,
        private readonly DoNotContact $doNotContact,
        private readonly EmailModel $emails,
    ) {
    }

    /**
     * Add a note to a contact, e.g. a summary of a phone call or a wish for the next stay.
     *
     * @return array<string, mixed>
     */
    public function addContactNote(RequestContext $context, int $contactId, #[Schema(minLength: 1, maxLength: 5000)] string $text, #[Schema(enum: ['general', 'email', 'call', 'meeting'])] string $type = 'general'): array
    {
        $lead = $this->contact($context, $contactId);
        $note = new LeadNote();
        $note->setLead($lead);
        // Notes are shown as HTML in Mautic; the text of an assistant is plain text.
        $note->setText(nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE)));
        $note->setType($type);
        $note->setDateTime(new \DateTime());
        $this->notes->saveEntity($note);
        $this->auth->audit('lead', $contactId, 'add_note', ['note_id' => $note->getId()]);

        return ['message' => 'Note added.', 'id' => $note->getId()];
    }

    /**
     * Add tags to a contact and remove others. Tags can move a contact into dynamic segments and their campaigns.
     *
     * @param list<string> $add
     * @param list<string> $remove
     *
     * @return array<string, mixed>
     */
    public function setContactTags(RequestContext $context, int $contactId, array $add = [], array $remove = []): array
    {
        $lead = $this->contact($context, $contactId);
        $add  = $this->tagNames($add);
        foreach ($add as $tag) {
            if (str_starts_with($tag, '-')) {
                throw new ToolCallException('Tags cannot start with "-". Use "remove" to take a tag away.');
            }
        }
        $this->leads->modifyTags($lead, $add, $this->tagNames($remove));
        $this->auth->audit('lead', $contactId, 'tags', ['add' => $add, 'remove' => $remove]);

        return ['contact_id' => $contactId, 'tags' => array_values(array_map(static fn (Tag $tag): string => (string) $tag->getTag(), $lead->getTags()->toArray()))];
    }

    /**
     * Mark a contact as Do Not Contact, e.g. because the person asked for no more messages. This cannot be undone here: only a person can allow contact again, in Mautic.
     *
     * @param string $channel email, sms, whatsapp or another channel
     * @param string $reason  Why, in a few words
     *
     * @return array<string, mixed>
     */
    public function setDoNotContact(RequestContext $context, int $contactId, #[Schema(pattern: '^[a-z_]{2,30}$')] string $channel = 'email', #[Schema(maxLength: 500)] string $reason = ''): array
    {
        $lead = $this->contact($context, $contactId);
        $this->doNotContact->addDncForContact($contactId, $channel, DoNotContactEntry::MANUAL, '' === $reason ? 'Set by an AI assistant' : $reason);
        $this->auth->audit('lead', $contactId, 'do_not_contact', ['channel' => $channel]);

        return ['message' => sprintf('Contact %d gets no more messages by %s.', $lead->getId(), $channel)];
    }

    /**
     * Send a published template email to ONE contact now. Contacts marked Do Not Contact do not get it. Call with dryRun first, show the user recipient and subject, and send only after they confirm. Needs the scope mcp:emails:send.
     *
     * @return array<string, mixed>
     */
    public function sendEmailToContact(RequestContext $context, int $emailId, int $contactId, bool $dryRun = false): array
    {
        $lead  = $this->contact($context, $contactId);
        $email = $this->emails->getEntity($emailId);
        if (!$email instanceof Email || !$email->getId()) {
            throw new ToolCallException(sprintf('Email %d not found.', $emailId));
        }
        $this->auth->requireEntityAccess($context, $email, 'email:emails', 'view');
        if ('template' !== $email->getEmailType()) {
            throw new ToolCallException('This is a segment email. Only template emails can be sent to a single contact.');
        }
        if (!$email->isPublished()) {
            throw new ToolCallException('The email is not published.');
        }
        if (null === $lead->getEmail() || '' === $lead->getEmail()) {
            throw new ToolCallException('The contact has no email address.');
        }
        if (DoNotContactEntry::IS_CONTACTABLE !== $this->doNotContact->isContactable($lead, 'email')) {
            throw new ToolCallException('The contact is marked Do Not Contact for email.');
        }

        $result = ['email' => $email->getName(), 'subject' => $email->getSubject(), 'recipient' => $lead->getEmail()];
        if ($dryRun) {
            return ['dry_run' => true, 'message' => 'Dry run, nothing sent.'] + $result;
        }

        $fields = ['id' => $contactId] + $lead->getProfileFields();
        if (null !== $lead->getOwner()) {
            $fields['owner_id'] = $lead->getOwner()->getId();
        }
        $sent = $this->emails->sendEmail($email, $fields, ['source' => ['mcp', 0], 'return_errors' => true]);
        if (true !== $sent) {
            throw new ToolCallException('The email was not sent: '.implode(' ', array_filter((array) $sent, 'is_string')));
        }
        $this->auth->audit('email', $emailId, 'send_to_contact', ['contact_id' => $contactId]);

        return ['message' => 'Sent.'] + $result;
    }

    private function contact(RequestContext $context, int $id): Lead
    {
        $this->auth->user($context);
        $lead = $this->leads->getEntity($id);
        if (!$lead instanceof Lead || !$lead->getId()) {
            throw new ToolCallException(sprintf('Contact %d not found.', $id));
        }
        $this->auth->requireEntityAccess($context, $lead, 'lead:leads', 'edit');

        return $lead;
    }

    /**
     * @param array<mixed> $tags
     *
     * @return list<string>
     */
    private function tagNames(array $tags): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $tag): string => is_scalar($tag) ? trim((string) $tag) : '', $tags))));
    }
}
