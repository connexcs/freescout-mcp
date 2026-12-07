# Mutation tools and audit behavior

Mutation tools are absent from `tools/list` unless both controls are enabled:

```dotenv
MCP_SERVER_MUTATIONS_ENABLED=true
```

An administrator must also enable **Manage → Settings → MCP Server → Write tools**. Disabling either control removes the tools without affecting read access.

## Tools

| Tool | Behavior |
| --- | --- |
| `freescout_add_note` | Creates a published internal note using FreeScout's note domain behavior and events. |
| `freescout_update_ticket` | Changes status and/or assignee, creating FreeScout's normal line-item threads and events. `-1` unassigns. |
| `freescout_create_draft_reply` | Creates an unpublished reply draft and adds it to the Drafts folder. It never sends mail. |
| `freescout_send_reply` | Creates a published customer-visible reply and schedules FreeScout's normal delivery workflow. `confirm_send: true` is mandatory on every call. |
| `freescout_create_ticket` | Creates a new email conversation with a published initial message and schedules FreeScout's normal delivery workflow. `confirm_send: true` is mandatory. |
| `freescout_set_ticket_tags` | Replaces the complete tag set on a ticket when the FreeScout Tags module/schema is available. Only existing tag names are accepted. |

Bodies are accepted as plain text, escaped before storage, and limited to 100,000 characters. CC/BCC lists accept at most 50 validated addresses each. The assignee must be available to the ticket's mailbox.

`freescout_create_ticket` accepts either `customer_id`, `customer_email`, or both. If only an email is supplied, the existing FreeScout customer is reused when found and otherwise a customer may be created. Ticket creation and reply sending are intentionally distinct from draft creation because they cause customer-visible delivery to be scheduled.

Every mutation call requires an `idempotency_key` of 8–128 safe characters. Retrying the same tool, token, key, and arguments returns the original result with `replayed: true`. Reusing a key with different arguments is rejected. The stored request fingerprint is keyed with the module token pepper; message content is not stored in the idempotency row.

## Customer-visible confirmation and delivery state

`freescout_send_reply` and `freescout_create_ticket` require the literal boolean `confirm_send: true` on each call. There is no implicit conversion from a draft to a sent reply, and `freescout_create_draft_reply` continues to guarantee that it does not send mail.

Customer-visible operations create the published thread with the selected conversation recipient before invoking FreeScout's standard user-reply/user-created-conversation events and undo/background-action delivery flow. A successful MCP response contains `delivery_state: scheduled` and `sent: false`. This means the conversation/thread mutation was committed and FreeScout delivery was scheduled; it does **not** claim that the downstream mail transport has already delivered the message.

The confirmation argument is part of the idempotent request fingerprint. Clients must not retry a send with a new idempotency key after an uncertain response; reuse the original key so the server can replay the known result instead of initiating a second mutation.

## Tags

`freescout_set_ticket_tags` has replace semantics. It accepts existing tag names only; the MCP server deliberately does not create global tag definitions because permission to update a conversation does not imply permission to manage the global Tags catalogue. Unknown names are rejected.

Tag reads and mutations are exposed only when a compatible Tags schema is detected. Tag reads are constrained to tags associated with conversations visible to the authenticated user, and global tag counters are not exposed.

## Transactions and authorization

Existing-ticket mutations load the conversation with a row lock and check FreeScout's `update` policy inside the mutation transaction. Ticket creation verifies access to the requested mailbox and validates any requested assignee against that mailbox. Requested transitions are validated before the corresponding domain change.

An inaccessible ticket and a missing ticket both return `Ticket not found.` Tags are exposed only when a compatible Tags schema is detected. Tag reads are constrained to tags associated with conversations visible to the authenticated user.

Published replies and newly created conversations follow FreeScout's normal conversation/thread fields, events, folder counters and background-delivery hooks. Mutations, idempotency state, and audit records are transactionally coordinated by the existing mutation executor.

## Audit data

`mcpserver_audit_logs` records successful, replayed, denied, validation-failed, and internal-failure outcomes. It stores actor/token identifiers, tool and target identifiers, the idempotency key, an error classification, and safe metadata such as body length, requested status, assignee ID, recipient count, tag count, and whether a customer-visible operation was explicitly confirmed.

Bearer tokens, message bodies, note text, email addresses, tag contents, and unnecessary customer data are not logged. Audit retention is operator-managed; deleting old audit and completed idempotency rows does not affect FreeScout tickets.

### Draft formatting and recipients

`freescout_create_draft_reply` accepts `body_format: "plain"` (default) or
`"markdown"`. Markdown uses CommonMark with raw HTML escaped, unsafe link schemes
blocked, nesting capped at 20, and FreeScout's editor HTML purifier applied before
storage. Paragraphs, lists, emphasis, inline code and fenced code blocks are supported.
Code is escaped as text. Input is limited to 100,000 UTF-8 characters; rendered Markdown
is limited to 500,000 bytes. No external model or attachment fetch is involved.

Each of `to`, `cc`, and `bcc` independently overrides recipients when supplied, with
at most 50 validated addresses per field. Omitted TO inherits the latest published
outbound message's nonempty TO, falling back to the conversation customer for a first
reply. Omitted CC/BCC inherit current conversation values (including explicit empty
lists), or the last outbound values if the conversation field is unavailable. Empty
CC/BCC arrays clear them. TO must contain at least one address; explicit `to: []`
and an unavailable inherited TO are rejected instead of silently readdressing a draft.
Invalid inherited addresses require an explicit override.

Example: `{"ticket_id":7,"body":"**Summary**\n\n- First step","body_format":"markdown","to":["customer@example.test"],"cc":[],"idempotency_key":"draft-format-001"}`.
Drafts retain user attribution and update permission checks. They stay in draft state;
no send events or delivery jobs run. New options participate in the idempotency hash;
audits contain counts/format/lengths, never body text or addresses.

Design reference: [Very Good Plugins draft recipients](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/draft-recipients.ts).
This implementation uses the native editor and an independent CommonMark renderer.
