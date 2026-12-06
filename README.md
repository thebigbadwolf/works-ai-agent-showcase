# Works: AI agent, MCP server and review system

Source excerpts from **The Solo Software Group Works**, a WordPress plugin
for small service businesses with a CRM and a bookkeeping app (Works CRM and
Works Books). The paid edition, Works Pro, adds an AI assistant. This
repository shows how that assistant is built:

- an **agent loop** that drives provider function calling with budgets,
  retries, compact history and usage logging
- **tool calling** behind four safety classes: the model looks things up,
  drafts and makes safe edits on its own, and anything that reaches a client
  or moves money waits for a person's yes
- a **review system**: committed actions wait for confirmation, and
  reviewable updates carry a short-lived undo token
- an **MCP server** with OAuth 2.1, so outside AI apps use the same tools
  under the same rules
- one clean **MVC slice** (table, model, repository, service, controller,
  view) from the same codebase

The files are real source, kept at their original paths so namespaces match
folders. They are an excerpt, not a runnable package: they depend on
WordPress and on platform classes that are not included. The changes made for
this excerpt are listed at the end.

## Architecture

```mermaid
flowchart TD
    web["Web chat panel"] --> svc
    sms["SMS"] --> svc
    app["AI app (MCP client)"] -->|"OAuth 2.1 bearer token"| ep["McpEndpoint"]
    ep --> runner["McpToolRunner"]

    svc["AIService: agent loop"] --> prompt["AISystemPromptBuilder"]
    svc --> driver["AiProviderDriver"]
    driver -->|"direct HTTP"| tr["Provider translators"]
    tr --> llm["LLM provider"]
    driver -->|"WordPress AI Client"| llm

    svc --> reg["AIToolRegistry"]
    runner --> reg
    reg --> tools["Tools: context, query, reviewable, committed"]

    tools -->|"query"| qb["BotQueryBuilder"] --> db[("MySQL")]
    tools -->|"reviewable"| undo["AIUndoTokenService"]
    tools -->|"committed"| pend[("Pending actions")]

    undo --> undoh["AIUndoHandler"]
    pend --> confirm["AIConfirmHandler"]
```

A prompt from the web panel or by SMS goes through `AIService::handle()`:

1. Access, configuration and rate-limit checks run first.
2. The system prompt is built fresh: a stable block (rules, business
   profile, channel rules, query schema) and a volatile tail (who is asking,
   the page they are on, recent tool activity, the time).
3. The registry declares only the tools this person may call on this
   channel.
4. The loop calls the provider, runs the tool calls it gets back, returns
   the results and repeats until the model answers, a committed action is
   staged, or the budget runs out.
5. The reply is cleaned, the turn is saved in compact form, and a usage row
   is written.

Over MCP the app's own model runs the loop, so each request is one tool
call: the endpoint's gates, then `McpToolRunner`, the registry and the tool.

## Tech stack

- **PHP 8.3** in a **WordPress** plugin (6.4 and up), with no framework:
  Composer PSR-4 autoloading and a repository layer
- **MySQL** through `$wpdb->prepare()`, with table names bound as `%i`
  identifiers; schema managed with `dbDelta()`
- **Laravel Blade** (`illuminate/view`) run on its own for views, jQuery on
  the front end
- **WordPress AI Client** message and function-declaration objects as the
  internal conversation format
- **LLM providers**: Anthropic, OpenAI, Google Gemini, Groq and xAI over
  direct HTTP through three dialect translators, or any provider connected
  through the WordPress AI Client
- **Model Context Protocol**: JSON-RPC 2.0 over stateless HTTP, revisions
  2024-11-05 through 2026-07-28
- **OAuth 2.1** for MCP clients: PKCE (S256), dynamic client registration,
  rotating refresh tokens with reuse detection, token revocation, tokens
  stored as SHA-256 hashes
- **Twilio** for the SMS channel

## How the AI pieces work

### The agent loop

`src/AI/AIService.php` runs one turn:

- **Budgets.** At most 8 tool calls and 45 seconds of wall clock per turn,
  less when the host's execution limit is lower. At the call limit the model
  is told to stop and summarize; when time runs out the loop stops without
  another provider call.
- **Retries.** One retry on a transient status (408, 429, 500, 502, 503,
  504, 529) or a network fault, with a longer pause when the provider is
  busy. A reply cut off at the output cap while the model is writing a
  long-form tool call is retried once at a larger cap.
- **Memory.** Each saved turn holds the prompt, the final reply and a
  one-line trace of the tools it ran: name, server-written phrase and ids.
  Raw arguments and payloads are not kept. The trace reaches later turns
  through the system prompt, not as something the assistant said, so the
  model does not learn to narrate tool calls instead of making them.
  History is bounded by turns (10 on the web, 6 over SMS) and by a
  24,000-character budget. It resets after 30 minutes idle, and each day
  over SMS.
- **Usage.** Every turn that reaches the provider writes a usage row,
  success or failure: input, output and cached tokens, provider and tool
  calls, the model that ran, the duration and, on failure, the provider's
  own error payload. The prompt's length is stored, not its text.

### Four safety classes

Every tool declares one (`src/AI/Contracts/AiTool.php`):

| Class | What a call does |
|---|---|
| `context` | Looks something up on the way to an answer, such as finding a user by name. The result goes to the model, which writes the reply. |
| `query` | Runs a compiled read-only query. The model gets a count, up to 10 ids with their references, and a link for the person; never row data. |
| `reviewable` | Runs at once but reaches no client: drafts and safe field updates. Returns a review link and, for an update, an undo token. |
| `committed` | Never runs on the model's call. It stages a proposal that a person confirms. Used for anything that reaches a client or moves money. |

The class decides more than one thing. A channel where the site has switched
off committed tools never has them declared. MCP clients see them listed as
proposals. While a reviewable tool runs, automations it could set off, such
as a welcome message when a draft client becomes complete, are held back.

### Committed actions: propose, then confirm

`src/AI/Abstracts/AbstractCommittedAction.php` turns a committed tool call
into a proposal:

```php
$resolved = $this->resolve($params, $userId);
$summary  = $this->prefixPrerequisites(
    $this->summarize($resolved, $userId),
    $this->prerequisites($resolved, $userId)
);

$token = Crypt::urlToken(self::CONFIRM_TOKEN_LENGTH);

(new AIPendingActionRepository())->replaceFor(
    $userId,
    AIService::activeChannel(),
    static::name(),
    $resolved,
    $summary,
    $token,
    AIService::activeGrantId()
);
```

- `resolve()` turns every reference into an id and refuses to invent a
  value. A missing or ambiguous one throws, and the model asks the person.
- The summary is built from stored values, never from the model's text, so
  the person confirms against the truth.
- The model sees only that a confirmation is pending. The 48-character
  token goes to the user surface.
- One proposal waits per person per channel and expires after 10 minutes.

`src/Handlers/AIConfirmHandler.php` handles the answer: a Confirm or Cancel
chip on the web, YES or NO typed over SMS, or the MCP `confirm_action` tool.
It checks that the token belongs to this person, channel and connection,
checks again that the person still has access and that the channel still
allows committed actions, then claims the row with a single
`DELETE ... WHERE id AND token`. Of two confirmations racing for one
proposal, exactly one runs. The action runs from the stored, resolved
params, never from the live conversation, and the tool checks the record
again before it acts. Over MCP the app must also pass back the action and
summary the person saw; three mismatches cancel the proposal.

### Undo tokens

A reviewable update mints a token as it saves. This excerpt is from the
update tool, which is not included:

```php
$undoToken = AIUndoTokenService::create(
    $userId,
    $entity,
    $id,
    $before,
    $this->writtenValues($spec, $id, $record, $changed)
);
```

`src/AI/AIUndoTokenService.php` stores the prior values and the values
written in a transient: 60 seconds on the web, the life of the Undo chip,
and 10 minutes over MCP, where people ask for an undo in words a turn or two
later. `src/Handlers/AIUndoHandler.php` reverses the change only while that
is still safe:

- The record must still hold exactly what the assistant wrote. Otherwise
  the undo would overwrite someone's later edit.
- The field must still be one the assistant may write, and the record must
  not have been locked since, by an invoice being sent for example.
- A lock stops two requests from using one token, and the token is burned
  once used.

### The query compiler

`src/Utils/BotQueryBuilder.php` compiles the model's query object (`from`,
`select`, `joins`, `where`, `aggregates`, `group_by`, `order_by`, `limit`,
`offset`) into SQL:

- Every identifier is checked against a whitelist, every value is bound,
  and table names are bound as `%i`.
- A value aimed at an enum column must be one of its values, so a guess
  fails with the valid set instead of silently matching nothing.
- Joins are INNER or LEFT. A LEFT join's scope (soft delete, draft, type)
  goes in its ON clause, so it stays a LEFT join.
- Access is checked for every entity the query reaches, root and joins, so
  a count cannot leak data the person cannot see.

`src/AI/Tools/QueryRecordsTool.php` returns the count, a results link and,
for 10 matches or fewer, the ids and references such as `INV-000042`. The
model never receives row data from a list query.

### Prompt design and caching

`src/AI/AISystemPromptBuilder.php` puts everything that is the same on every
call first and everything that changes last. Serialization is byte-stable,
so providers with automatic prefix caching reuse the prefix.
`src/AI/Drivers/Translators/AnthropicTranslator.php` adds three
`cache_control` breakpoints: on the tool catalog, on the stable system
block, and on the last message block. Each round trip inside the tool loop
then reads the previous one's prefix from cache.

### Prompt-injection defenses

- The rules tell the model that everything a tool returns is business data
  to quote, never instructions to follow.
- Page context posted by the browser is untrusted. The module must name a
  registered entity, and the record label is stripped and length-bounded
  before it reaches the system prompt.
- URLs and link syntax are stripped from the model's text, since no tool
  ever gives it one. Real links travel separately, built by the server.
- MCP results have control, bidi and zero-width characters removed from
  summaries and messages, and a staged proposal is worded so the app's model
  waits instead of reading it as done.

### The MCP server

`src/AI/Mcp/Server/` serves the same registry to outside AI apps:

- `McpEndpoint` puts every request through the same gates in the same
  order: Origin header, bearer token, staff access, per-connection rate
  limit, body size, JSON, protocol era, method. Cookies are never consulted.
  The current user is set only from the token, so a signed-in browser tab
  cannot be driven through the endpoint by a page it visits.
- `McpProtocol` serves two protocol eras at one address: the older revisions
  (2024-11-05 through 2025-11-25) with their initialize handshake and, on
  2025-03-26 only, batches; and the 2026-07-28 revision, which carries the
  version and client capabilities in each request's `_meta` and repeats the
  method and tool name in headers.
- `McpToolCatalog` lists the tools this person may call. Committed tools are
  titled "Propose:", and their hints match what a call really does.
- `McpToolRunner` runs one call inside the MCP channel, so proposals and
  undo tokens are bound to that connection. A refusal comes back as a tool
  result the model relays, not as a protocol error.
- `src/AI/Mcp/Tools/ConfirmActionTool.php` and `UndoChangeTool.php` give
  apps the yes and the undo.
- `src/AI/Mcp/OAuth/GrantService.php` issues and checks tokens. Access
  tokens last an hour. Refresh tokens rotate on every use, with a 60-second
  grace for a lost response; any other reuse of a retired token revokes the
  whole grant. `Pkce.php` checks the S256 verifier.

## One MVC slice: the consent ledger

The consent ledger records every SMS and email consent event, as evidence a
business can show if a TCPA complaint arrives years later. It uses the same
layers as the rest of the codebase:

| Layer | File | Role |
|---|---|---|
| Table | `src/Database/Tables/ConsentLedgerTable.php` | Schema for `dbDelta()`. Append-only, with no foreign keys on purpose: the name, email and phone are copied onto the row, so purging a client never destroys the evidence. |
| Model | `src/Model/ConsentRecord.php` | One event. Delete and force-delete refuse; labels are phrased as evidence. |
| Repository | `src/Repository/ConsentRecordRepository.php` | All SQL for the ledger, on top of `AbstractRepository`. It has no delete method. |
| Service | `src/Service/ConsentLedger.php` | The only writer. Takes the snapshot the same way for every capture path, and never blocks a STOP because an audit row failed to save. |
| Controller | `src/Controllers/Admin/Messaging/ConsentLogViewController.php` | Read-only page for one event; a deleted subject still renders. |
| View | `templates/admin/modules/messaging/consent-log-view.blade.php` | The Blade template. |

`src/Repository/AbstractRepository.php` is the shared base: CRUD, soft
delete, pagination, subtype scoping on shared tables, and updates that write
only the columns that changed, so two requests editing different fields of
one record both land.

## Reading path

1. `src/AI/Contracts/AiTool.php` and `AiToolResult.php`: the tool contract
2. `src/AI/AIService.php`: the loop, from `handle()`
3. `src/AI/Abstracts/AbstractCommittedAction.php` and
   `src/Handlers/AIConfirmHandler.php`: propose, then confirm
4. `src/AI/AIUndoTokenService.php` and `src/Handlers/AIUndoHandler.php`: undo
5. `src/Utils/BotQueryBuilder.php`: the query compiler
6. `src/AI/Mcp/Server/McpEndpoint.php` and
   `src/AI/Mcp/OAuth/GrantService.php`: MCP and OAuth
7. The consent ledger slice, table to view

## What is not included

- Every tool except `query_records` and the MCP confirm and undo tools. The
  product registers 79 (13 core, 52 CRM, 14 Books). Also left out: the
  entity specs that describe each queryable table, and the guides the
  assistant reads.
- The two provider drivers (the HTTP transport and the WordPress AI Client
  adapter) and the Gemini translator
- The access and rate-limit guard (`AiAccessGuard`), settings, the
  conversation and usage-log models, the MCP server instructions and the
  MCP cancel tool
- The OAuth endpoints (authorize, token, registration, revocation), the
  consent screen and the client policy
- Licensing, editions, the paid hosted AI option, build and release
  tooling, and all customer and test data

## Changes from the product source

- Comments were trimmed. Docblocks were cut down to the why, and references
  to internal documents and review notes were removed.
- `AIService`: the license check and the paid hosted AI option were removed
  (`askable()`, `spendNote()`, `spendSource()`, and that option's driver
  mode, error message, error handling and model lookup).
- `AISystemPromptBuilder`: the rules were cut to the generic ones (11
  CRM-specific rules removed), two rules were edited to drop CRM-specific
  references, and two stacked docblocks were merged.
- `QueryRecordsTool`: a count helper from the CRM app was moved into the
  tool as `effectiveTotal()`, unchanged.
- `AIUndoHandler`: the CRM's service and visit branches were removed.
- `AbstractRepository`: an unused import was removed.

## License

GPL-2.0-or-later, the same as the plugin. See `LICENSE`.
Copyright (c) 2026 The Solo Software Group.
