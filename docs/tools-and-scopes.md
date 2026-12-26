# Tool and scope reference

Every tool runs as the FreeScout user who owns the personal token or approved the OAuth connection. MCP scopes never grant mailbox or ticket permissions.

## Scopes

| Scope | Meaning |
| --- | --- |
| `mcp:read` | Discover and call read tools within current FreeScout permissions. |
| `mcp:write` | Discover and call mutation tools when both server write gates and FreeScout update permission also allow them. Requesting write includes read. |
| `offline_access` | OAuth compatibility scope indicating durable refresh use. Refresh tokens are issued with or without it. It is not a resource permission and is not accepted as a replacement for read or write. |

Personal tokens carry read and write capability, but write tools remain absent unless both operator gates are enabled. OAuth tokens expose only their approved scopes.

## Core tools

| Tool | Kind | Required scope | Availability |
| --- | --- | --- | --- |
| `freescout_get_ticket` | Read | `mcp:read` | Always |
| `freescout_get_ticket_context` | Read | `mcp:read` | Always |
| `freescout_get_ticket_threads` | Read | `mcp:read` | Always |
| `freescout_search_tickets` | Read | `mcp:read` | Always; tag filtering requires compatible Tags schema |
| `freescout_get_mailboxes` | Read | `mcp:read` | Always |
| `freescout_search_customers` | Read | `mcp:read` | Always |
| `freescout_search_users` | Read | `mcp:read` | Always; regular users can retrieve only themselves |
| `freescout_add_note` | Write | `mcp:write` | Both write gates enabled |
| `freescout_update_ticket` | Write | `mcp:write` | Both write gates enabled |
| `freescout_create_draft_reply` | Write | `mcp:write` | Both write gates enabled; never sends |
| `freescout_send_reply` | Write | `mcp:write` | Both write gates enabled; explicit `confirm_send: true` required |
| `freescout_create_ticket` | Write | `mcp:write` | Both write gates enabled; use `draft: true` to save unsent, or `confirm_send: true` to schedule delivery |

Customer-visible reply/ticket creation follows FreeScout's normal undo/background-delivery workflow. A successful tool result reports `delivery_state: scheduled` and `sent: false`; it means the published thread was committed and delivery was scheduled, not that SMTP delivery has already completed.

All lists use opaque cursor pagination with a maximum page size of 100. Mutation calls require a unique 8–128 character idempotency key. See [Read tools](read-tools.md) and [Mutation tools](mutation-tools.md) for fields and behavior.

## Tags compatibility

The following tools appear only when a compatible FreeScout Tags schema is available:

| Tool | Kind | Required scope |
| --- | --- | --- |
| `freescout_get_ticket_tags` | Read | `mcp:read` |
| `freescout_search_tags` | Read | `mcp:read` |
| `freescout_set_ticket_tags` | Write | `mcp:write` |

Tag reads expose only tags associated with conversations visible to the authenticated user and omit global counters. Tag replacement accepts existing tag names only; MCP does not create global tag definitions. If a tag filter is supplied while Tags support is unavailable, the request is rejected rather than silently returning unfiltered tickets.

## Knowledge Base compatibility

The following tools appear only when the `knowledgebase` module is active and the adapter recognizes mailbox-scoped article and category tables:

| Tool | Required scope |
| --- | --- |
| `freescout_search_kb_articles` | `mcp:read` |
| `freescout_get_kb_article` | `mcp:read` |
| `freescout_search_kb_categories` | `mcp:read` |
| `freescout_get_kb_category` | `mcp:read` |

The Knowledge Base integration is optional. It has no separate installation switch and does not make the MCP module depend on the Knowledge Base module. If schema compatibility or mailbox ownership cannot be proven, all four tools remain absent. Activating or deactivating Knowledge Base changes the private user-specific catalogue after its cache hint expires or the client reconnects.

### Search filters and pagination

`freescout_search_tickets` supports `created_since` and `updated_since` as inclusive
ISO timestamps with seconds and a timezone (for example `2026-12-01T09:00:00Z`), or
positive integer durations such as `7d`, `24h`, and `30m`. Both relative filters are
evaluated against the same instant at service entry in UTC, with second precision.
Use absolute timestamps to freeze the boundary across pagination requests.

`assignee` accepts `any`, `unassigned`, or `user`; `user` requires `assignee_id`.
An existing `assignee_id` without a mode continues to select that user. Other modes
cannot be combined with an ID. `state` defaults to `published`; `deleted` explicitly
selects deleted tickets, still subject to the native FreeScout view policy and mailbox
and assigned-only restrictions. Draft conversations are excluded from search.

`page` is one-based, uses `limit` as page size, and cannot be supplied with
`cursor`. Offsets must fit a platform integer; there is no fixed page-count cap.
Numbered responses add `page` and `next_page`; all responses retain
`next_cursor`. No global counts are exposed. Both modes order by descending ticket ID
and skip denied records before counting results, scanning until an authorized lookahead
or exhaustion. For a stable dataset both enumerate every authorized match. New records
can shift numbered pages; cursor traversal excludes newly inserted higher IDs. Changes
to filters, authorization, or existing records can affect either mode between calls.

Example: `{"query":"timeout","created_since":"7d","assignee":"unassigned","state":"published","page":1,"limit":20}`.
The subject/body/customer search remains available and filters combine with AND.
Design reference: [Very Good Plugins search implementation](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/freescout-api.ts).
This implementation uses native FreeScout queries rather than the reference REST API.

### Deterministic ticket analysis

`freescout_analyze_ticket` is read-only and accepts `ticket_id`, `max_threads`
(default 50, maximum 100), and an optional thread `cursor`. It uses existing authorized
ticket lookup and published-thread retrieval; missing and inaccessible tickets both
return `Ticket not found.`. It never fetches attachment contents, changes a ticket,
or calls an external model/API. No API key is required for analysis.

The structured output schema is registered with the tool and defined in
`Analysis/TicketAnalysisSchema.php`. Fields are:

| Field | Meaning |
| --- | --- |
| `ticket_id`, `method` | Target ID and `deterministic_heuristics` |
| `issue_description` | Oldest customer excerpt in the retrieved window, or null |
| `classification` | Tentative `bug`, `feature_request`, `configuration`, `third_party`, or `unknown`, with reported/negated evidence |
| `signals` | Reported, negated, or steps-described reproduction signals and team-note testing claims |
| `code_snippets`, `error_messages` | Heuristic excerpts, not verified code or errors |
| `attachments` | Metadata only: thread ID, attachment ID, name, MIME type, size |
| `coverage` | Thread count, next cursor, partial flag, and reasons |

Evidence includes `thread_id`, `source` (`customer_claim`, `team_note`, `team_reply`,
or `unknown`), and an excerpt. Keyword matching is English-language and deterministic;
negations such as “not a bug” and “not reproduced” do not become positive assertions.
Ambiguous and conflicting classifications remain unknown. These are claims in ticket
text, potentially quoted or outdated, and never prove a root cause, reproduction, fix,
or suggested solution. Team testing is extracted only from identifiable team notes.
No WordPress-specific product assumptions are built in.

Threads are retrieved in pages of at most 25, newest first. Each call analyzes at most
5,000 characters per body and 50,000 characters total, inspecting the retrieved window
oldest first. Replies at the serializer's 50,000-character cap conservatively count as
partial. Evidence is capped at 20 classification items and signals, 10 code/error
excerpts each, 20 attachments, and 500 characters per evidence excerpt (1,000 for the
description). This bounds the UTF-8 JSON result below 256 KiB. More threads, shortened
bodies, or capped arrays set `coverage.partial` and the corresponding reason
(`more_threads`, `body_truncated`, `output_truncated`). Use `coverage.next_cursor` to
analyze an older window; classifications describe each window independently, not an
aggregate of unseen history. Attachment names are limited to 200 characters and MIME
types to 100. No global ticket counts are returned.

Design reference: [Very Good Plugins analyzer](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/ticket-analyzer.ts)
and [output types](https://github.com/verygoodplugins/mcp-freescout/blob/63f3226efe286841112e6d3a44e7875127178359/src/types.ts).
This independent PHP implementation keeps their deterministic signal-extraction approach
while adding provenance, negation, unknown/conflicting outcomes, and bounded pagination.
