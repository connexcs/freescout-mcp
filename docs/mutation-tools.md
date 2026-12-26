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
| `freescout_create_ticket` | Creates a new email conversation with a published initial message and schedules FreeScout's normal delivery workflow (`confirm_send: true`), or saves the initial message as an unsent draft (`draft: true`). |
| `freescout_set_ticket_tags` | Replaces the complete tag set on a ticket when the FreeScout Tags module/schema is available. Only existing tag names are accepted. |

Bodies are accepted as plain text, escaped before storage, and limited to 100,000 characters. CC/BCC lists accept at most 50 validated addresses each. The assignee must be available to the ticket's mailbox.

`freescout_create_ticket` accepts either `customer_id`, `customer_email`, or both. If only an email is supplied, the existing FreeScout customer is reused when found and otherwise a customer may be created. Use `draft: true` to add the new ticket's initial message to FreeScout's Drafts folder without scheduling delivery; `confirm_send` must be omitted in that mode. Otherwise, `confirm_send: true` is required. Draft mode returns the ticket and thread IDs with `state: "draft"` and `delivery_state: "not_scheduled"`.

Both draft operations accept an optional `author_user_id`. Drafts default to the authenticated FreeScout user. An administrator can select another active agent who can access the mailbox and, for replies, the ticket. FreeScout uses the draft author to decide who can open and send the draft from the editor.

Every mutation call requires an `idempotency_key` of 8–128 safe characters. Retrying the same tool, key, and arguments with the same personal token or OAuth connection returns the original result with `replayed: true`. An OAuth connection keeps its keys when its access token is refreshed; reconnecting through a new authorization starts a new set of keys. Reusing a key with different arguments is rejected. The stored request fingerprint is keyed with the module token pepper; message content is not stored in the idempotency row.

## Customer-visible confirmation and delivery state

`freescout_send_reply` and non-draft `freescout_create_ticket` require the literal boolean `confirm_send: true` on each call. There is no implicit conversion from a draft to a sent reply, and draft operations guarantee that they do not schedule mail.

Customer-visible operations create the published thread with the selected conversation recipient before invoking FreeScout's standard user-reply/user-created-conversation events and undo/background-action delivery flow. A successful MCP response contains `delivery_state: scheduled` and `sent: false`. This means the conversation/thread mutation was committed and FreeScout delivery was scheduled; it does **not** claim that the downstream mail transport has already delivered the message.

The confirmation argument is part of the idempotent request fingerprint. Clients must not retry a send with a new idempotency key after an uncertain response; reuse the original key so the server can replay the known result instead of initiating a second mutation.

## Recipient restriction

Ticket content is written by outside parties and can try to instruct the connected model; see [Prompt injection](security.md#prompt-injection). `confirm_send` is an argument the model supplies itself, so it is not evidence of human approval.

Set `MCP_SERVER_RESTRICT_RECIPIENTS=true` (default `false`, recommended whenever write tools are enabled) to limit who write tools can address:

- `cc` and `bcc` on `freescout_send_reply`, and `to`, `cc` and `bcc` on `freescout_create_draft_reply`, may contain only addresses already on the ticket: the ticket's customer email, that customer's other known emails, the ticket's current CC/BCC, and TO/CC/BCC of its published threads. Unsent drafts do not count. Comparison is case-insensitive.
- `freescout_create_ticket` accepts a `customer_email` only when it belongs to an existing customer the authenticated user can access. No customer is created.

Rejected calls change nothing, return a tool error that names the restriction, and are audited as `denied`. Omitted draft recipients are still inherited from the ticket. The restriction does not affect recipients a person enters in the FreeScout editor.

## Tags

`freescout_set_ticket_tags` has replace semantics. It accepts existing tag names only; the MCP server deliberately does not create global tag definitions because permission to update a conversation does not imply permission to manage the global Tags catalogue. Unknown names are rejected.

Tag reads and mutations are exposed only when a compatible Tags schema is detected. Tag reads are constrained to tags associated with conversations visible to the authenticated user, and global tag counters are not exposed.

## Transactions and authorization

Existing-ticket mutations load the conversation with a row lock and check FreeScout's `update` policy inside the mutation transaction. Ticket creation verifies access to the requested mailbox and validates any requested assignee against that mailbox. Requested transitions are validated before the corresponding domain change.

An inaccessible ticket and a missing ticket both return `Ticket not found.` Tags are exposed only when a compatible Tags schema is detected. Tag reads are constrained to tags associated with conversations visible to the authenticated user.

Published replies and newly created conversations follow FreeScout's normal conversation/thread fields, events, folder counters and background-delivery hooks. Mutations, idempotency state, and audit records are transactionally coordinated by the existing mutation executor.

## Audit data

`mcpserver_audit_logs` records successful, replayed, denied, validation-failed, and internal-failure outcomes. It stores actor/token identifiers, tool and target identifiers, the idempotency key, an error classification, and safe metadata such as body length, requested status, assignee ID, recipient count, tag count, and whether a customer-visible operation was explicitly confirmed.

Bearer tokens, message bodies, note text, email addresses, tag contents, and unnecessary customer data are not logged. Audit retention is operator-managed through [`mcpserver:prune`](configuration.md#pruning-old-data); deleting old audit and completed idempotency rows does not affect FreeScout tickets.

### Incremental tag editing and creation

`freescout_set_ticket_tags` retains its default `action: "replace"`; `tags: []`
explicitly clears all assignments. `action: "add"` or `"remove"` requires 1–50 names
and preserves unrelated assignments. Names are trimmed and deduplicated case-insensitively.
Removing an absent or inaccessible name is a no-op; adding/replacing an unknown or
inaccessible name fails without exposing the global tag catalogue. Use existing
`freescout_get_ticket_tags` and `freescout_search_tags` for permission-scoped reads;
responses never include global usage counters.

New global names require all of: `create_missing: true`, an authenticated FreeScout
administrator, and `MCP_SERVER_TAG_CREATION_ENABLED=true` (default false), in addition
to the usual write-tool controls and `mcp:write` scope. Conversation update permission
alone cannot create global tags. No creation flag is needed to edit visible existing
tags. Creation is supported on the existing compatible Tags schema (name and ID,
optional counter and timestamps, with defaults for any module-specific columns).

Run the module migrations before enabling creation. On MySQL/MariaDB and PostgreSQL,
tag edits lock the target conversation before reading assignments; concurrent MCP
add/remove calls on that ticket read the preceding committed set rather than
overwriting it. Creation first locks a migration-seeded singleton row before any
conversation reads establish a database snapshot; this serializes MCP-created names
across tickets. The transaction-entry requirements below protect these guarantees.
Retries reuse a completed idempotency response; all writes roll back together on failure.
SQLite does not support these row locks: competing writers may fail with `SQLITE_BUSY`
and require a client retry with the same idempotency key. Blocking serialization is
not guaranteed on SQLite; its integration coverage uses isolated fixtures. Other
integrations that edit tags must use compatible locking/uniqueness rules to coordinate
with MCP writers.
Audits contain the action, creation flag and count, never tag names.

Examples: `{"ticket_id":7,"action":"add","tags":["priority"],"idempotency_key":"tag-add-0001"}`;
`{"ticket_id":7,"action":"remove","tags":["priority"],"idempotency_key":"tag-remove-0001"}`.
Design reference: [Very Good Plugins tag edits](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/freescout-api.ts).
Native locked edits avoid the reference REST read/replace race.

Concurrent database regression check (empty disposable MariaDB/MySQL database only):

```sh
APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 \
DB_DATABASE=mcpserver_tag_concurrency_test DB_USERNAME=test DB_PASSWORD=local-test \
php scripts/freescout-tag-concurrency.php /path/to/freescout
```

The script synchronizes two independent PHP/database connections at their actual
SELECT FOR UPDATE attempts, verifies parent-held locks block acquisition, races
conflicting replacements and checks that one complete set wins, then races case variants of one new global name across different tickets. It verifies
blocked row-lock acquisition, preserved assignments, a single tag, and correct counters.
It refuses a nonempty database; use a fresh database for each run.

Removal resolves names only against the target ticket’s assigned tags, so absent removals
remain harmless regardless of global catalogue size. Add/replace name lookups first use the native name index. If database collation does not
resolve a Unicode case variant (or the name is absent), the fallback inspects at most
`MCP_SERVER_TAG_LOOKUP_SCAN_LIMIT` rows (default 2,000; clamped to 200–10,000).
An unresolved lookup that reaches this bound is rejected without writes, rather than
assuming a name is absent and creating a duplicate. Exact existing names still work
beyond the fallback bound. Administrators of large catalogues can increase the limit
within the stated maximum; lookup work under locks remains bounded.

### Draft formatting and recipients

`freescout_create_draft_reply` accepts `body_format: "plain"` (default) or
`"markdown"`. Markdown uses CommonMark with raw HTML escaped, unsafe link schemes
blocked, nesting capped at 20, and FreeScout's editor HTML purifier applied before
storage. Paragraphs, lists, emphasis, inline code and fenced code blocks are supported.
Code is escaped as text. Images are not supported: each Markdown image is replaced with
its alt text and its URL is discarded. Links are kept. Input is limited to 100,000
UTF-8 characters; rendered Markdown is limited to 500,000 bytes. No external model or
attachment fetch is involved.

Each of `to`, `cc`, and `bcc` independently overrides recipients when supplied, with
at most 50 validated addresses per field. Omitted TO inherits the latest published
outbound message's nonempty TO, falling back to the conversation customer for a first
reply. Omitted CC/BCC inherit current conversation values (including explicit empty
lists), or the last outbound values if the conversation field is unavailable. Empty
CC/BCC arrays clear them. TO must contain at least one address; explicit `to: []`
and an unavailable inherited TO are rejected instead of silently readdressing a draft.
Invalid inherited addresses require an explicit override.

For a Markdown draft reply with no inherited recipient, provide at least one explicit `to` address. A missing recipient produces a tool validation error.

Example: `{"ticket_id":7,"body":"**Summary**\n\n- First step","body_format":"markdown","to":["customer@example.test"],"cc":[],"idempotency_key":"draft-format-001"}`.
Drafts retain user attribution and update permission checks. They stay in draft state;
no send events or delivery jobs run. New options participate in the idempotency hash;
audits contain counts/format/lengths, never body text or addresses.

Design reference: [Very Good Plugins draft recipients](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/draft-recipients.ts).
This implementation uses the native editor and an independent CommonMark renderer.

PostgreSQL tag mutations explicitly select `READ COMMITTED` at the start of the
executor-owned transaction, before reading the idempotency table. Each statement
after a waited-for mutex therefore sees the preceding creator's committed tag.
Caller-owned transactions at another isolation level are rejected instead of changing
an existing snapshot or risking duplicate case variants. The repository also checks
this requirement for direct callers. This policy applies to all tag actions, including
conflicting replacements. The PostgreSQL concurrency job starts workers with a
`REPEATABLE READ` session default, uses the real idempotency executor and audit tables,
checks the effective isolation at each lock attempt, and verifies replayed retries.

MySQL/MariaDB tag edits require a fresh module-owned transaction. Both public tools
and direct repository calls reject caller-owned transactions, since an earlier
`REPEATABLE READ` snapshot would survive row-lock acquisition. The executor grants
one repository entry into its fresh transaction; that permission is consumed before
reads and hooks, and cleared on completion or failure. Other mutation tools retain
their existing transaction behavior. Tag-name keys use full Unicode case folding,
including Greek sigma variants and multi-character folds such as `ß` to `ss`.

If a legacy catalogue contains several tags with the same folded name, add reuses
an assigned equivalent instead of attaching another global row. Replace retains
the lowest-ID assigned equivalent for each requested name; remove detaches every
assigned equivalent. No global rows are renamed or deleted.

For unassigned names, lookup prefers a visible equivalent. Hidden equivalents are
remembered as existing names and cannot authorize duplicate creation. The bounded
scan may reject a lookup before finding a visible equivalent beyond its limit.
Denial/error audit writes remain best effort: when invoked inside a caller-owned
transaction, its later rollback can also roll back that audit. Successful mutations
and their audits remain atomic; public MCP requests normally enter without an
ambient caller transaction.
