<?php

namespace Modules\McpServer\Mutations;

use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Modules\McpServer\Tools\CallbackToolHandler;
use Modules\McpServer\Security\McpRequestContext;

final class MutationToolCatalogue
{
    private $tools;
    private $policy;
    private $context;

    public function __construct(MutationToolService $tools, MutationPolicy $policy, ?McpRequestContext $context = null)
    {
        $this->tools = $tools;
        $this->policy = $policy;
        $this->context = $context;
    }

    public function enabled(): bool
    {
        $principal = null === $this->context ? null : $this->context->principal();
        return $this->policy->enabled() && (null === $principal || $principal->hasScope('mcp:write'));
    }

    public function register(Builder $builder): void
    {
        $idempotency = [
            'type' => 'string', 'minLength' => 8, 'maxLength' => 128,
            'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$',
            'description' => 'Caller-generated key reused only when retrying this exact operation.',
        ];

        $draftAuthor = ['type' => 'integer', 'minimum' => 1, 'description' => 'Draft owner. Defaults to the authenticated user. Administrators can select another eligible FreeScout user.'];

        $this->add($builder, 'freescout_add_note', 'Add internal note', 'Add an internal note to an accessible ticket. This does not send a customer reply.', [$this->tools, 'addNote'], [
            'type' => 'object', 'properties' => [
                'ticket_id' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100000, 'description' => 'Plain-text internal note.'],
                'idempotency_key' => $idempotency,
            ], 'required' => ['ticket_id', 'body', 'idempotency_key'], 'additionalProperties' => false,
        ], false, false);

        $this->add($builder, 'freescout_update_ticket', 'Update ticket', 'Change an accessible ticket status and/or assignee using FreeScout domain behavior. Use -1 to unassign.', [$this->tools, 'updateTicket'], [
            'type' => 'object', 'properties' => [
                'ticket_id' => ['type' => 'integer', 'minimum' => 1],
                'status' => ['type' => 'string', 'enum' => ['active', 'pending', 'closed', 'spam']],
                'assignee_id' => ['type' => 'integer', 'minimum' => -1, 'not' => ['const' => 0]],
                'idempotency_key' => $idempotency,
            ], 'required' => ['ticket_id', 'idempotency_key'], 'anyOf' => [['required' => ['status']], ['required' => ['assignee_id']]], 'additionalProperties' => false,
        ], true, false);

        $this->add($builder, 'freescout_create_draft_reply', 'Create draft reply', 'Create, but never send, a draft reply on an accessible ticket. No customer-visible action occurs.', [$this->tools, 'createDraftReply'], [
            'type' => 'object', 'properties' => [
                'ticket_id' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100000, 'description' => 'Draft body; plain text by default. Images are not supported in markdown drafts.'],
                'body_format' => ['type' => 'string', 'enum' => ['plain', 'markdown'], 'default' => 'plain', 'description' => 'Body format. In markdown, images are replaced with their alt text; links are kept.'],
                'author_user_id' => $draftAuthor,
                'to' => array_merge($this->emailList(), ['minItems' => 1]), 'cc' => $this->emailList(), 'bcc' => $this->emailList(), 'idempotency_key' => $idempotency,
            ], 'required' => ['ticket_id', 'body', 'idempotency_key'], 'additionalProperties' => false,
        ], false, true);

        $this->add($builder, 'freescout_send_reply', 'Send reply', 'Schedule a customer-visible reply on an accessible ticket. confirm_send=true is mandatory on every call.', [$this->tools, 'sendReply'], [
            'type' => 'object', 'properties' => [
                'ticket_id' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100000, 'description' => 'Plain-text customer-visible reply.'],
                'cc' => $this->emailList(), 'bcc' => $this->emailList(),
                'status' => ['type' => 'string', 'enum' => ['active', 'pending', 'closed']],
                'confirm_send' => ['type' => 'boolean', 'const' => true, 'description' => 'Explicit confirmation that this call may send email to the customer.'],
                'idempotency_key' => $idempotency,
            ], 'required' => ['ticket_id', 'body', 'confirm_send', 'idempotency_key'], 'additionalProperties' => false,
        ], true, true);

        $this->add($builder, 'freescout_create_ticket', 'Create ticket', 'Create a new email ticket. Set draft=true to save the initial message without sending; otherwise confirm_send=true is mandatory.', [$this->tools, 'createTicket'], [
            'type' => 'object', 'properties' => [
                'mailbox_id' => ['type' => 'integer', 'minimum' => 1],
                'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 998],
                'customer_id' => ['type' => 'integer', 'minimum' => 1],
                'customer_email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 191],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100000],
                'assignee_id' => ['type' => 'integer', 'minimum' => -1, 'not' => ['const' => 0]],
                'status' => ['type' => 'string', 'enum' => ['active', 'pending', 'closed']],
                'author_user_id' => $draftAuthor,
                'draft' => ['type' => 'boolean', 'default' => false, 'description' => 'Save the initial message as an unsent draft.'],
                'confirm_send' => ['type' => 'boolean', 'const' => true],
                'idempotency_key' => $idempotency,
            ], 'required' => ['mailbox_id', 'subject', 'body', 'idempotency_key'],
            'anyOf' => [['required' => ['customer_id']], ['required' => ['customer_email']]],
            'oneOf' => [
                [
                    'properties' => ['draft' => ['const' => false]],
                    'required' => ['confirm_send'],
                    'not' => ['required' => ['author_user_id']],
                ],
                [
                    'properties' => ['draft' => ['const' => true]],
                    'required' => ['draft'],
                    'not' => ['required' => ['confirm_send']],
                ],
            ],
            'additionalProperties' => false,
        ], true, true);

        if ($this->tools->tagsAvailable()) {
            $this->add($builder, 'freescout_set_ticket_tags', 'Set ticket tags', 'Edit tags on an accessible ticket: replace (default), add, or remove. Global creation requires explicit opt-in and administrator authorization.', [$this->tools, 'setTicketTags'], [
                'type' => 'object', 'properties' => [
                    'ticket_id' => ['type' => 'integer', 'minimum' => 1],
                    'tags' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]],
                    'action' => ['type' => 'string', 'enum' => ['add', 'remove', 'replace'], 'default' => 'replace'],
                    'create_missing' => ['type' => 'boolean', 'default' => false, 'description' => 'Allow new global tags; administrators only and requires MCP_SERVER_TAG_CREATION_ENABLED.'],
                    'idempotency_key' => $idempotency,
                ], 'required' => ['ticket_id', 'tags', 'idempotency_key'], 'additionalProperties' => false,
            ], true, false);
        }
    }

    /** Open-world tools reach external recipients or choose who they will be. */
    private function add(Builder $builder, string $name, string $title, string $description, callable $handler, array $schema, bool $destructive, bool $openWorld, bool $idempotent = true): void
    {
        $builder->add(
            new Tool($name, $title, $schema, $description, new ToolAnnotations(null, false, $destructive, $idempotent, $openWorld), outputSchema: ['type' => 'object', 'additionalProperties' => true]),
            new CallbackToolHandler($handler)
        );
    }

    private function emailList(): array
    {
        return ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'format' => 'email', 'maxLength' => 191]];
    }
}
