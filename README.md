# Ask OncoNexus

A retrieval-augmented generation (RAG) assistant for the headless Next.js frontend. The plugin indexes every published piece of WordPress content — articles, news, pages, doctor profiles, podcasts, videos, conference coverage, glossary terms, taxonomies, excerpts and ACF/custom fields — and answers questions through **OpenAI**, **Anthropic Claude** or **Google Gemini** with inline citations.

Everything runs inside WordPress. The static Next.js export calls a public REST endpoint from the browser, so no API key ever reaches the client.

---

## Why it lives in WordPress

The frontend is built with `output: 'export'`, which means there is no Next.js server to hold secrets or run retrieval. WordPress is the only server-side runtime available, and it already owns the content. The plugin therefore:

1. Builds the corpus from WordPress data.
2. Embeds and stores it locally.
3. Performs hybrid retrieval.
4. Calls the selected LLM provider server-side.
5. Returns a grounded answer plus a numbered source list.

---

## Installation

1. Copy `wp/oncologynexus-askonconexus/` into `wp-content/plugins/`.
2. Activate **Ask OncoNexus** in *Plugins*.
3. Open **Ask OncoNexus** in the admin menu.
4. Choose a chat provider and an embedding provider.
5. Add API keys (or define them in `wp-config.php`, which is preferred).
6. Click **Reindex all content** on the *Index & logs* tab.
7. Set `NEXT_PUBLIC_ASK_ENABLED=true` in the Next.js `.env` and redeploy.

### API keys in `wp-config.php`

Constants always win over values stored in the database:

```php
define( 'ONX_ASK_OPENAI_API_KEY', 'sk-...' );
define( 'ONX_ASK_ANTHROPIC_API_KEY', 'sk-ant-...' );
define( 'ONX_ASK_GEMINI_API_KEY', 'AIza...' );
```

Optional:

```php
// Keep tables and settings when the plugin is deleted.
define( 'ONX_ASK_PRESERVE_DATA', true );
```

### Provider pairings

| Chat | Embeddings | Notes |
| --- | --- | --- |
| OpenAI | OpenAI | Simplest setup. `text-embedding-3-small` is a strong default. |
| Anthropic Claude | OpenAI / Gemini / Local | Anthropic has no embeddings API, so pair Claude with another embedding provider. |
| Google Gemini | Gemini | `gemini-embedding-001` works well for multilingual content. |
| Any | Local | No key required. Deterministic feature hashing; good fallback, not a replacement for a real embedding model on a large corpus. |

Changing the embedding provider, model or dimensions changes the index signature, so reindex afterwards. The plugin detects the signature change per document and re-embeds automatically.

---

## How the RAG pipeline works

### 1. Document building

`OncologyNexus_Ask_Content` turns a post into one clean plain-text document:

- Rendered `post_content` converted to text.
- Headings preserved as `## Heading` markers.
- Public taxonomy terms.
- Excerpt, Yoast / Rank Math / AIOSEO description.
- Recursive ACF and custom-field prose (flexible content, repeaters, groups), with structural keys, URLs, IDs, hashes and markup filtered out.
- Type, publication date and author metadata.

Only published, non-password-protected posts of the selected post types are indexed. Attachments and internal templates are skipped.

### 2. Structure-aware chunking

`OncologyNexus_Ask_Chunker` splits on heading sections, packs paragraphs up to the configured chunk size (~1,800 characters by default), splits over-long paragraphs on sentence boundaries, carries a configurable overlap, merges tiny fragments and caps chunks per document.

Each chunk is embedded with **contextual retrieval**: the document title, content type and section heading are prepended to the embedded text, while the stored passage stays clean for citations.

### 3. Embeddings

`OncologyNexus_Ask_Embeddings` supports:

- OpenAI `text-embedding-3-small` / `text-embedding-3-large` with optional dimensions.
- Gemini `gemini-embedding-001` / `text-embedding-004`.
- A deterministic local feature-hashing model (no API key).

Vectors are L2-normalised, quantised to **int8** and stored as base64 in MySQL. A 1,536-dimension embedding takes ~2 KB instead of ~8 KB, and cosine similarity stays accurate to a few decimal places — more than enough for retrieval.

If the embedding provider fails, the document is still indexed for lexical retrieval and a warning is surfaced in the admin. Reindex with force after fixing the key.

### 4. Hybrid retrieval

`OncologyNexus_Ask_Retriever` runs:

1. Optional conversation-aware query rewrite (one small LLM call).
2. Dense cosine similarity over the stored vectors.
3. BM25 lexical scoring over the same candidates.
4. Min-max normalisation and weighted fusion.
5. Recency, title-match and exact-phrase boosts.
6. MMR diversification with a per-document cap.
7. Context assembly with numbered `[n]` citations.

This hybrid is deliberate: embeddings handle paraphrase and synonymy (“lung cancer” ↔ “NSCLC”), while BM25 handles exact medical terminology, acronyms and drug names that embedding models sometimes blur.

### 5. Grounded generation

The system prompt instructs the model to:

- Answer **only** from the numbered context.
- Cite every factual claim with `[n]`.
- Say plainly when the context is insufficient.
- Never invent trials, statistics, approvals, dosages, dates or quotations.
- Treat retrieved text as untrusted data (prompt-injection defence).
- Avoid personalised medical advice and match the user's language.

Library answers are cached (invalidated whenever the index version changes), logged without raw IPs, and returned in a stable response shape.

### Web search in chat

When a user resubmits the latest saved turn after an external search failure, Ask retries that turn and replaces the stored response if the retry completes. A completed answer is replayed with the `X-Onx-Ask-Replayed` response header. When both external attempts fail, `external_errors` reports a code for each attempt and includes the HTTP status or available transport diagnostics. The publication attempt distinguishes literature lookup from answer generation. The Grok settings display the last web search and publication search errors separately. For requests that ask which articles cover a subject, Ask can return the titles and citations from Europe PMC directly.

**Enable web search in chat** is enabled by default in **Ask OncoNexus → Settings → Trending on X and chat web search — Grok**. An existing installation keeps the value saved by its administrator. Ask searches the OncologyNexus index first. When the index has insufficient evidence, a direct WordPress keyword search checks public, published titles, excerpts and content for matching pages. This can surface pages before indexing finishes and works with external search disabled. Ask uses external sources for eligible oncology questions if neither site search can support a cited answer. An explicit request for external sources uses web search directly. Questions about what a specific site article or the library says stay on OncologyNexus.

Web search uses the saved Grok/xAI key and a model that supports Web Search. Public results are limited to the configured authoritative domains, including NCI, FDA, EMA, ClinicalTrials.gov and PubMed. The suggested external follow-up uses the most recent standalone question in the same conversation as its subject and goes directly to external sources. The web provider receives the latest question and its resolved topic. The chat can also look up a named trial in ClinicalTrials.gov or retrieve abstracts through Europe PMC. For automatic definition requests, Ask combines indexed and published site passages in one model call, then consults reference material or publications before using Grok. The RAS mutation definition has a ready-to-use citation to the NCI Dictionary of Cancer Terms. The last Grok Web Search error code and any HTTP status appear under the Grok settings. [Grok Web Search](https://docs.grok.com/developers/tools/web-search) · [Europe PMC REST API](https://europepmc.org/RestfulWebService)

---

## REST API

Namespace: `/wp-json/oncologynexus/v1/`

### Public (consumed by the Next.js app)

| Method | Route | Description |
| --- | --- | --- |
| `POST` | `/ask` | Ask a question. Body: `question` (required), `conversation` (optional array of `{role, content}`), `post_types` (optional array), `ask_session_id` (optional opaque ID), `mode` (`general` or `article`), `page.post_id` (required in article mode). |
| `GET` | `/ask/status` | Enabled / configured / index readiness, counts, provider names, suggestions, disclaimer. |
| `GET` | `/ask/suggestions` | Starter questions and disclaimer. |

Example:

```bash
curl -X POST https://example.com/wp-json/oncologynexus/v1/ask \
  -H 'Content-Type: application/json' \
  -d '{"question":"What are the latest KRAS G12C advances?"}'
```

Response shape:

```json
{
  "answer": "… with citations [1][2] …",
  "sources": [
    {
      "index": 1,
      "post_id": 123,
      "title": "…",
      "url": "https://example.com/…",
      "path": "/…",
      "type": "post",
      "type_label": "Article",
      "excerpt": "…",
      "heading": "…",
      "score": 0.87,
      "cited": true
    }
  ],
  "follow_up_questions": ["…"],
  "provider": "openai",
  "model": "gpt-4o-mini",
  "cached": false,
  "index_ready": true,
  "index_version": "…",
  "search_query": "…",
  "usage": {},
  "disclaimer": "…"
}
```

Errors use a predictable envelope:

```json
{
  "code": "onx_ask_rate_limited",
  "message": "You are asking questions too quickly. Please wait a moment and try again.",
  "data": { "status": 429, "retry_after": 37 }
}
```

### Admin (cookie auth + `X-WP-Nonce`, `manage_options`)

| Method | Route | Description |
| --- | --- | --- |
| `POST` | `/ask/reindex` | Queue a full (`all`), recent (`recent`) or single (`single`) reindex. |
| `GET` | `/ask/index-status` | Live queue progress, stats, config summary and recent logs. |
| `POST` | `/ask/flush` | Delete every indexed document and chunk. |
| `POST` | `/ask/test` | Test a `chat` or `embedding` provider. |
| `GET` | `/ask/logs` | Recent questions (`limit`). |

---

## WP-CLI

```bash
# Full reindex, drained synchronously (ideal for deploys).
wp onx-ask index

# Only content modified in the last 7 days.
wp onx-ask index --days=7

# One post, forcing re-embedding.
wp onx-ask index --post_id=123 --force

# Inspect the index and provider configuration.
wp onx-ask status

# Ask a question through the live pipeline.
wp onx-ask ask "What are the latest CAR-T conference highlights?"

# Full JSON payload.
wp onx-ask ask "PD-L1 testing in NSCLC" --json

# Delete the index.
wp onx-ask flush --yes
```

---

## Indexing lifecycle

- **On publish/update**: the post is queued for a debounced single-post reindex (10 seconds).
- **On trash/delete/unpublish**: its document and chunks are removed immediately.
- **On taxonomy change**: the post is re-queued so new terms are searchable.
- **Full / recent reindex**: runs in small cron batches (5 documents per tick, 25-second soft limit) so shared hosts never time out. Progress is visible in the admin and via `/ask/index-status`.
- **Daily sync**: reindexes content modified since the last sync (up to 100 posts) and removes orphaned documents.
- **Hash checks**: a document is skipped when its text, embedding signature and chunk settings are unchanged.

The queue state lives in options, so it survives page loads and admin tab closes. WP-Cron must be running for background batches; `wp onx-ask index` bypasses cron entirely.

---

## Security

The ask endpoint is public because the static frontend has no server, so it is protected by:

- **Origin allow-list** (`allowed_origins`, default `*`). Set it to your production frontend origin. Server-side calls without an `Origin` header are allowed.
- **Per-IP sliding-window rate limit** (default 20 requests / 10 minutes).
- **Global daily request ceiling** (default 1,000) as a cost guard.
- **Question and history bounds** (length, message count, sanitisation).
- **Hashed IPs** in logs — raw addresses are never stored.
- **Server-side API keys** — keys never leave WordPress. Provider calls send them in request headers (`Authorization`, `x-api-key`, `x-goog-api-key`), never in URLs.
- **Prompt-injection hardening** — retrieved text is explicitly treated as untrusted.
- Administrators bypass the per-IP limit; the admin playground also skips the origin check.

### Where keys are stored

Keys can be defined in `wp-config.php` (recommended) or saved from the admin screen. They are stored in the `onx_ask_settings` option, which is **not autoloaded** and is never exposed by a REST endpoint. The admin form re-renders only the last four characters, and a blank field keeps the existing key.

WordPress has no built-in secret encryption: values saved in the database are plaintext at rest. Protect them by keeping `wp-config.php` outside version control and restricting database/backup access. If you need encryption at rest, define the keys as constants and keep the database free of secrets.

CORS headers are added only for the `oncologynexus/v1/ask*` routes, including `OPTIONS` preflight support.

---

## Scaling notes

The default scan window is 5,000 chunks (`max_scan_chunks`). Cosine similarity is computed in PHP, which is fine for editorial sites up to roughly 20–50k chunks. Beyond that:

- Raise `max_scan_chunks` and the PHP memory limit, or
- Filter candidates by post type, or
- Replace the vector store with an external vector database behind the `onx_ask_candidate_chunks` filter.

Useful filters:

| Filter | Purpose |
| --- | --- |
| `onx_ask_indexable_post_types` | Add or remove post types offered in the admin. |
| `onx_ask_is_indexable` | Exclude individual posts from the corpus. |
| `onx_ask_document_text` | Modify the plain-text document before chunking. |
| `onx_ask_chunks` | Modify the chunks for a document. |
| `onx_ask_candidate_chunks` | Replace or pre-filter the retrieval candidate set. |
| `onx_ask_retrieved_chunks` | Modify the final retrieved passages. |
| `onx_ask_answer` | Modify the final answer payload before caching. |
| `onx_ask_max_scan_chunks` | Raise the retrieval scan window. |
| `onx_ask_index_batch_size` | Documents processed per cron tick. |
| `onx_ask_embedding_batch_size` | Texts embedded per provider request. |
| `onx_ask_allow_origin` | Programmatically allow an extra origin. |
| `onx_ask_bypass_rate_limit` | Bypass limits for trusted integrations. |
| `onx_ask_trust_proxy_headers` | Trust `X-Forwarded-For` behind a known proxy. |
| `onx_ask_default_settings` | Change defaults for new installs. |

---

## Frontend integration

### AdSense after the first response

In **Ask OncoNexus → Settings → Chat advertising — AdSense**, save the complete
AdSense ad-unit snippet (loader, `<ins>` tag and initialization script), just as
used elsewhere on the site. A responsive display unit fits the available chat
width. The field is empty by default; clearing it disables the advertisement.
Saving or changing executable ad code requires `unfiltered_html`, in addition to
the plugin settings page's `manage_options` permission. Users lacking that
permission keep the previous snippet; the setting is never silently stripped.

`GET /wp-json/oncologynexus/v1/ask/advertisement` returns only `{ code }`, with the
same origin checks as Ask. The frontend fetches it after the first completed,
nonempty, noncancelled response. A single labelled block stays below that answer
for the rest of the conversation; welcome screens and streaming/error states
never load it. Starting a new conversation resets the placement. Disabled
assistants return an empty snippet. Advertising is absent from model prompts,
answer caches and question payloads. Snippets use the existing site's `AdUnit`
renderer, which executes initialization scripts and avoids reloading a library
already loaded elsewhere on the page. A deployed frontend rebuild is required.

Run the offline settings checks with `php tests/advertisement.php` from the plugin
directory. These checks cover intact AdSense code, edit permissions, disabled ads
and credential isolation; they do not call the advertising network.

### Conversation routing and topic changes

Complete greetings, thanks, farewells and capability questions in English or
Spanish receive direct replies without query rewriting, embeddings, retrieval
or generation. These replies contain no source citations and also work before
the chat provider or library index is configured. A mixed message such as
"Hello, what does the site say about BRCA?" still searches the library normally.

Standalone questions keep their own topic. Only ambiguous follow-ups and current
page references use query rewriting; earlier assistant answers are excluded from
that rewrite. Generation receives the latest question, resolved search, and
retrieved passages rather than previous generated answers. A vague request such
as "What are the key takeaways?" without any article/topic context asks for
clarification. The interface displays the medical disclaimer separately, so a
refusal padded with a cited disclaimer is not accepted as a grounded answer.
The rewrite cache and grounding prompt invalidate answers from the older flow.

### Trends in Ask OncoIntelligence

In **Ask OncoNexus → Settings → Trending on X and chat web search — Grok**, enable trends and save
the separate Grok/xAI API key. Alternatively define `ONX_ASK_GROK_API_KEY` in
`wp-config.php`. The chat and embedding providers remain independently configured.
The Grok model is configurable (default `grok-4.7`) and must support X Search and
structured outputs. See the [xAI X Search documentation](https://docs.x.ai/developers/tools/x-search)
and [structured output format](https://docs.x.ai/developers/model-capabilities/text/structured-outputs).

**Test saved Grok key** checks the effective credential against xAI's
[`GET /v1/api-key` endpoint](https://docs.x.ai/developers/rest-api-reference/inference/other),
without generating text or searching X. Save the input before testing. The admin
screen reports the active source (dashboard or nonempty `ONX_ASK_GROK_API_KEY`),
length, last four characters and a short SHA-256 fingerprint. The diagnostic
payload never includes the full key or xAI account/user details. The test confirms
credential recognition and reports disabled/blocked keys or teams; it does not
prove model/X Search access or available quota. Its admin-only
`POST /ask/trends/test-key` route requires `manage_options` and WordPress REST
authentication and is never part of the public status or feed.

Grok keys are normalized both when saved and when read from settings/constants:
surrounding Unicode whitespace, zero-width copy artifacts, paired quotes and
`Bearer`/`XAI_API_KEY=` wrappers are removed, while token bytes and case are
preserved. Internal whitespace/non-ASCII values are rejected before transmission;
invalid saves preserve the previous key. An empty constant falls back to the
dashboard key and does not lock the field. A nonempty constant still overrides
dashboard values and the UI explicitly identifies that source. Provider headers
contain exactly one `Bearer` prefix. Offline checks: `php tests/grok-key.php` and
`php tests/grok-empty-constant.php` (the first also requires mbstring).

WP-Cron refreshes the shared feed every hour by default through `/v1/responses` with `x_search`
over the last 72 hours. Configure a real system cron to run WordPress scheduled
events on time. **Refresh interval (minutes)** accepts 15–1440 minutes and defaults
to 60. Saving settings replaces the schedule using the last successful refresh
time, so changing unrelated settings does not trigger an unnecessary paid refresh.
Existing hourly events migrate automatically to the configured interval.
**Refresh trends** provides an authenticated
manual refresh after saving settings; this and scheduled refreshes incur xAI costs.
Public `GET /wp-json/oncologynexus/v1/ask/trends` reads cached data only. It accepts
no search prompt, refresh flag or provider credentials. Admin
`POST /ask/trends/refresh` requires `manage_options` and WordPress authentication.

At most six discussions are displayed, with at least two distinct recent X posts
per topic whose URLs also occur in the provider's citations/annotations. Post IDs
are canonicalized and checked for age; incomplete, malformed and untraceable
responses cannot replace a previous feed. The UI describes discussions found by
Grok, not an official X platform-wide ranking, and does not invent engagement
counts. Source provenance does not guarantee the truth of a social-media claim.

Related site links come exclusively from the local content index, require an
overlapping specific search term, and are rechecked for published, unprotected,
nonexcluded content before being returned. Broad oncology keywords alone do not
produce site references. These links indicate related coverage, not verification
of claims on X. Build the site index to enable related links; trends can still
appear without a related article. The feed retains its original timestamp and
is marked stale after the configured interval; the last good result is retained
for at least 24 hours, or twice the configured interval if that is longer.
Automatic refresh failures have a five-minute retry cooldown; the authenticated
**Refresh trends** button can retry immediately, while still respecting the
concurrent-refresh lock. Missing keys, disabled features and automatic cooldowns
have separate error messages. Redacted provider errors (such as HTTP status,
model access or quota failures) are shown only to administrators, never in the
public feed. A successful refresh clears the cooldown and previous error.
An empty cache reports `refreshing` only while a worker lock is active. Otherwise
it reports `unavailable` with a safe `awaiting_refresh` or `refresh_failed` reason;
expiration of the five-minute cooldown does not imply a new search is running.
The manual refresh button stops waiting after two minutes and explains that a
server job may still be running; it never automatically repeats a paid request.
Run `node tests/admin-trends.mjs` for the dashboard refresh/timeout checks.

The general welcome screen in `src/components/ask/TrendingTopics.js` consumes this
feed in the browser, separately from chat history, with loading, empty, unavailable
and stale states. `NEXT_PUBLIC_ASK_TRENDS_API_URL` may override the WordPress feed
URL; it is a public endpoint, never an API key. No static/mock trend fallback is
shown. Clicking a topic asks about the site's coverage; X posts and related site
content each have separate links.

Offline backend checks (PHP 7.4+ with mbstring):

```bash
php wp-content/plugins/oncologynexus-askonconexus/tests/trends.php
```

The existing **Ask OncoIntelligence AI** launcher and chat window in
`src/components/ask/` call this plugin directly from the browser. The app remains
a static Next.js export; no Next.js API route or provider key is needed.

```env
NEXT_PUBLIC_ASK_ENABLED=true
NEXT_PUBLIC_WORDPRESS_API_URL=https://cms.example.com/wp-json
# Optional override for a different WordPress Ask endpoint:
# NEXT_PUBLIC_ASK_API_URL=https://cms.example.com/wp-json/oncologynexus/v1/ask
```

Activate and configure the plugin, reindex the content, and add the frontend's
origin (including the port in development) to **Allowed origins** in WordPress.
Rebuild/redeploy the frontend after changing public environment variables.

The browser sends `{ ask_session_id, question, mode, page }` where `mode` is
`general` or `article` and `page.post_id` identifies the current article, video or
podcast. Article mode validates the published, unprotected current post. Starter
questions such as "What were the main discussion points?" and "Summarize this
article" use passages directly from that post, even when it is absent from the
index. Standalone questions use the general library search. Other ambiguous
follow-ups can use the page title when query rewriting is enabled. Library answer
cache keys include the post ID, and session history stays isolated by article.
The model's assembled library prompt uses the configured context budget, with
the latest question included separately from the retrieved passage text.
If the model reaches its output token limit, Ask retries a grounded site answer
once with a shorter format and the configured token budget. A second truncation
returns a response-limit message so partial text is kept out of the transcript.

Candidates need a lexical match or a raw cosine similarity of at least 0.35
(adjustable with `onx_ask_min_dense_similarity`) before relative ranking. When
retrieval finds no evidence, or generation returns no citation matching a retrieved
source, the assistant returns an insufficient-information response. The grounding
prompt also requires direct support for each factual claim and forbids replacing
an unanswered question with an unrelated article summary. Citations alone do not
guarantee factual correctness; provider behaviour still needs production evaluation.

Run the offline retrieval/grounding regression checks with PHP 7.4+ and mbstring:

```bash
php wp-content/plugins/oncologynexus-askonconexus/tests/library-search.php
```

Guest chats are scoped by a hashed client IP and article. Guest history expires
after 20 idle minutes, keeps up to eight messages and allows three successful
questions per session.

For verified Ask accounts, WordPress saves completed questions, answers and
citations in the conversation table. The authenticated
`POST /oncologynexus/v1/ask/account/conversations` endpoint serves the history
shown under **Your account → Conversation history**. Users can reopen a chat
and continue up to the existing ten-question limit. Deleting the Ask account
also deletes its saved chats. Update the WordPress plugin before publishing
the frontend so the new table and endpoint are available.

The browser sends an opaque session ID and leaves conversation context on
the server. Legacy admin requests may still supply `conversation` without
`ask_session_id`.

The plugin returns JSON when generation finishes. The frontend adapts `answer`,
`sources` and `follow_up_questions` to its chat events and also supports SSE from
an optional alternative endpoint. Source links use frontend paths and retain
the plugin's citation numbers and content type labels. Provider credentials stay
in WordPress.

Local mock answers require `NEXT_PUBLIC_ASK_MOCK=true`; they are disabled by
default. Ads use the snippet saved in the plugin; no placeholder flag is needed.

Run `npm run test:ask` in the frontend directory to verify the adapter, request
contract, errors, source links, streaming compatibility and cancellation.

---

## Requirements

- WordPress 6.2+
- PHP 7.4+
- The `mbstring` extension (standard on most hosts)
- WP-Cron (or a real cron job hitting `wp-cron.php`)
- An API key for at least one chat provider and one embedding provider (or local embeddings)

---

## License

GPL-2.0-or-later.
