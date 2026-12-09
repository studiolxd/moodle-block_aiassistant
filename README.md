# AI Assistant block for Moodle

`block_aiassistant` is a provider-neutral AI assistant block for Moodle 5.1–5.3.
The initial architecture targets OpenAI, Anthropic, and Google Gemini as equal chat
providers, with portable RAG and optional provider-native knowledge engines.

This repository is currently an alpha implementation. The authoritative design is
documented in `planificacion-block-aiassistant-moodle.md`.

## Current state

- Installable block skeleton.
- Initial XMLDB schema.
- Capabilities and configurable global safety limits.
- Administration CRUD for named OpenAI, Anthropic, Gemini, Voyage AI, and Qdrant
  connections, with encrypted API keys.
- Context-owned reusable assistants with inherited configuration scopes, base
  knowledge containers, and security audit records.
- Block placements that select a visible reusable assistant or create one inline,
  each with its own inherited configuration scope and knowledge overlay.
- Provider-neutral assistant chat bindings for OpenAI, Anthropic, and Gemini, with
  explicit inheritance, cached model selectors, and a manual identifier escape hatch.
- Credential-safe remote checks and cached model catalogues for OpenAI, Anthropic,
  and Gemini, performed automatically when an enabled connection is saved and
  retaining the last valid snapshot after failures. OpenAI discovery excludes
  non-chat model families.
- Provider-neutral text generation and incremental SSE adapters for OpenAI Responses,
  Anthropic Messages, and Gemini generateContent, with normalised usage and errors.
- Authorised Moodle persistence for conversations, ordered messages, idempotent runs,
  streaming drafts, terminal states, and normalised token usage.
- Effective-config chat orchestration plus an authenticated POST/SSE transport and
  first accessible Bootstrap/Mustache chat surface inside each block.
- Current-user conversation history with automatic first-message titles, reload
  recovery, conversation switching, and an explicit new-conversation action.
- Per-placement inline, modal, side drawer, floating-window, and full-page chat
  presentation modes using shared Bootstrap/Mustache markup, with an explicit
  per-placement "use site default" inheritance option and a global default
  presentation admin setting.
- Independently inherited instructions, output-token limits, and conversation
  starters, each with its own inherit/value/disabled mode.
- Per-block placement overrides and an effective configuration resolver for the
  global → assistant → placement chain.
- Installation and block loading verified on Moodle 5.2.2.
- A daily scheduled task that deletes conversations past their per-conversation
  retention deadline (cascading messages, runs, and usage), prunes usage and audit
  records past their configured retention windows, and scrubs stale failed-run error
  detail.
- A Privacy API provider covering conversations, messages, runs, usage, and audit
  records: per-user context discovery, data export, and erasure (with the security
  audit trail anonymised rather than deleted), plus bulk user-list support.
- Enforced global rate, daily quota, and concurrency limits (per user and per
  course) ahead of every new generation request, using the previously
  configuration-only limit settings.
- Automatic retry with backoff for transient provider failures (network errors,
  rate limiting, server errors) on buffered responses and on establishing a
  streaming connection, bounded by the configured maximum retries. Failures that
  occur after a stream has started delivering content are never retried.
- A v1 read-only Moodle tool set (course info, calendar, own progress, own grades,
  own assignment submissions, course participants), each capability-checked and
  scoped to the acting user's own data, independently inheritable per
  assistant/placement and configurable from the same admin forms as the other
  parameters, plus a site-wide default tools admin setting.
- A durable tool-call loop in the chat orchestrator: persists each tool request and
  result as its own conversation message, replays full tool history on every
  provider turn, and enforces the configured maximum tool iterations and maximum
  parallel tool calls per turn.
- Tool-calling wired end to end for all three chat providers: OpenAI Responses API
  (`function_call`), Anthropic Messages API (`tool_use`/`tool_result`, with
  consecutive tool results merged into one user turn as the API expects), and
  Google Gemini `generateContent` (`functionCall`/`functionResponse`) — each
  sending its native tool definitions and parsing/replaying tool calls for both
  buffered and streaming generation.
- An independently inheritable welcome message shown to the user before their first
  message in a new conversation, with a site-wide default admin setting.
- An optional assistant avatar image (Moodle file API upload, served through a
  dedicated pluginfile handler), shown next to the assistant's name in every
  presentation header and next to each of its chat message bubbles, alongside the
  current user's own Moodle profile picture next to their own messages.
- An independently inheritable web search toggle that enables each chat provider's
  own native web search tool (OpenAI `web_search`, Anthropic `web_search_20250305`,
  Gemini `googleSearch` grounding), separate from and combinable with this plugin's
  own Moodle tools, with a site-wide default admin setting.
- An independently inheritable automatic Moodle context toggle: when enabled, the
  current course's name, summary, and section structure are appended to the system
  instructions on every turn (refreshed live, not persisted), with no tool call
  required, and a site-wide default admin setting. Independent of and combinable
  with the on-demand Tools setting.
- A fourth inheritance mode, "extend the default", for instructions, welcome
  message, conversation starters, and tools: each scope's own value is appended to
  (not a replacement of) whatever was inherited from the scopes above it, applied
  independently at each of the global → assistant → placement layers. Not offered
  for settings where extending has no clear meaning (chat binding, output token
  limit, web search, automatic context). The same mechanism is intended to be
  reused for base + overlay knowledge bases once RAG is implemented.
- A portable RAG pipeline: OpenAI, Gemini, and Voyage AI embedding provider
  adapters; a text extractor covering plain text, Markdown, HTML, CSV, PDF
  (via the vendored `smalot/pdfparser` library — pure PHP, no system binaries),
  and modern Word `.docx` (parsed directly with `ZipArchive`/`DOMDocument`;
  legacy binary `.doc` and scanned/image-only PDFs remain out of scope, since
  OCR is not implemented); a paragraph-aware overlapping chunker; a knowledge
  document repository with SHA-256-based version deduplication; an ad-hoc task
  that extracts, chunks, embeds, and indexes each document version into a
  pluggable vector store; and an exact cosine-similarity retriever.
  Automatically offered to the model as a
  `search_knowledge_base` tool — independent of the on-demand Tools setting —
  whenever an assistant's base or a placement's overlay knowledge base has ready
  documents, reusing the same multi-provider tool-calling loop built for the
  Moodle tools. A shared `knowledge.php` page (linked from both the assistant and
  placement configuration pages) lets `manageknowledge` users upload, view the
  processing status of, and delete documents in the base or overlay knowledge base.
- A site-wide global knowledge base (linked from the plugin's general settings page)
  and a fourth, assistant-level "knowledge base" mode following the same
  inherit/value/extend/disabled pattern as the other inheritable settings: "use
  default" searches only the global knowledge base, "use a custom value" searches
  only the assistant's own, "extend the default" searches both, and "disable"
  searches neither. A placement's own overlay knowledge base is always searched
  in addition, regardless of this mode.
- Moodle 2 course backup, restore, and duplication support (`backup/moodle2`):
  a placement is included whenever its block is included in a course backup;
  an assistant owned by the course being backed up (created inline for it,
  not a shared platform/category assistant) is fully cloned, including its
  own settings, chat binding, and knowledge base documents; a shared
  system/category assistant is never cloned, only referenced by its public
  id, and re-linked to the same assistant on a same-site restore. Connection
  secrets are never included; a cloned chat binding keeps its connection only
  when that connection still exists on the destination site, otherwise the
  binding falls back to "inherit" and the cloned assistant is left
  `pending_configuration`. Conversations, messages, runs, usage, and audit
  records are never included. No chunk or vector is restored: every restored
  document is re-queued through the existing indexing ad-hoc task so
  embeddings are regenerated on the destination site. A shared assistant that
  cannot be resolved on restore (a genuinely different site, or the original
  was deleted) falls back to a minimal `pending_configuration` placeholder
  assistant instead of failing the restore.
- A pluggable RAG vector storage backend: the Moodle database remains the
  default (`moodle_vector_store`), and an optional external Qdrant backend
  (`qdrant_vector_store`) can be selected globally once an enabled Qdrant
  connection has passed a successful connection test. Each knowledge index
  gets its own dedicated, deterministically named Qdrant collection (tenant
  isolation by collection, never by a caller-supplied filter). Switching the
  global backend only affects newly created indexes — existing indexes keep
  their backend, since changing backends always requires an explicit
  re-index, never a silent migration — and a Qdrant failure during indexing
  or retrieval is always surfaced as a clean error, never a silent fallback
  to the Moodle backend.
- A GitHub Actions workflow (`.github/workflows/ci.yml`) running the standard
  `moodlehq/moodle-plugin-ci` pipeline (PHP lint, PHPCPD, PHPMD, Moodle code
  checker, PHPDoc checker, plugin structure validation, upgrade savepoint
  checks, Mustache lint, Grunt, PHPUnit, and Behat) across a matrix covering
  Moodle 5.1, 5.2 and 5.3 on PHP 8.2–8.4 and both PostgreSQL and MariaDB.
  Vendored third-party code declared in `thirdpartylibs.xml` is excluded from
  the linting and coding-style checks.
- Behat acceptance scenarios (`tests/behat/`): adding the block and creating
  an inline assistant from its configuration form, managing provider
  connections (including a validation failure path), and uploading a
  knowledge base document — plus a dedicated `@accessibility` scenario on
  each of those three UI surfaces using Moodle core's axe-core-backed
  `the page should meet accessibility standards` step. These run for real
  only in CI (or against a local Behat/Selenium environment); they were
  authored against, and syntax-validated with, the real Moodle 5.2.2 Behat
  parser, but have not been executed end to end in this project's own local
  development environment.

## Requirements

- Moodle 5.1 to 5.3 (`$plugin->supported = [501, 503]`). Moodle 4.5 is not supported: the block's
  interface relies on Bootstrap 5 (modal and offcanvas toggles), which Moodle ships from 5.0.
- PHP and database versions supported by the corresponding Moodle release.

## Continuous integration

Pushes and pull requests against `main` run the Moodle plugin CI matrix
described above. The workflow installs a full Moodle checkout per matrix
entry via `moodle-plugin-ci` and runs the plugin's own PHPUnit suite inside
it — this is independent of, and complementary to, running
`vendor/bin/phpunit` directly against the local development Moodle install
described in the project's planning document.

## License

GNU GPL v3 or later.
