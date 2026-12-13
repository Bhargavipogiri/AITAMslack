AITAM SLACK — QUESTION AND ANSWER MODERATION

CONFIGURATION
1. Copy `.env.example` to the project-root `.env` file.
2. Set `GROQ_API_KEY` for question/answer moderation and reply validation.
   `XAI_API_KEY` is optional and is only used for additional question/answer
   relevance checks. Never commit `.env`, paste API keys into source code, or
   expose them to the browser.
3. `XAI_MODEL` is optional and defaults to `grok-4.7`; it is not used for replies.
   Reply validation uses Groq Chat Completions with JSON mode.
4. `GROQ_MODEL` defaults to `openai/gpt-oss-safeguard-20b`. The account's available
   models are checked before each moderation request. Set another model only if it
   supports Groq Chat Completions JSON mode and is enabled for your account.
   The former `OPENAI_API_KEY` setting is accepted only when its value is a Groq
   `gsk_` key; `OPENAI_QUALITY_MODEL` is not used as a Groq model setting.
5. Student submissions use explicit ACCEPT/REJECT decisions. Provider errors and
   invalid model responses fail closed with a retry message; they are not saved to a
   pending-review queue.

DATABASE
Apply `database/migrations/2026_11_add_groq_moderation.sql` once to the existing
`aitamslack` database. It adds `publication_status` to the existing questions and
answers tables and creates the append-only `moderation_events` audit table. Existing
questions and answers are marked APPROVED. New submissions are approved only after a
valid AI acceptance; rejected and unavailable submissions are not saved. Do not rerun
the migration after it has already been applied.
Apply `database/migrations/2026_11_add_college_content_validation.sql` once as well.
It creates the append-only validation-result table and the staff-managed verified
college facts table. Existing installations must also apply
`database/migrations/2026_11_add_relevant_answer_validation_status.sql` to allow the
answer-relevance result code in the validation table. Apply
`database/migrations/2026_11_add_user_profile_image.sql` once to add the profile
image path used by student profile and avatar features. Apply
`database/migrations/2026_12_create_answer_replies.sql` to create the reply table and
`database/migrations/2026_12_create_college_source_index.sql` to create the official
source index. Apply
`database/migrations/2026_12_add_reply_submission_idempotency.sql` after creating the
reply table. It adds a nullable unique token column without changing existing replies.
Apply each migration once; preserve existing database records.

KNOWLEDGE RETRIEVAL
- The four existing files under `knowledge\` remain the initial reference and URL list.
- Run `C:\xampp\php\php.exe tools\refresh_college_sources.php` after setup and whenever
  you want to refresh indexed official pages. It reads URLs from those files, follows
  relevant department links from the official department listing, and only fetches
  HTTPS pages on `adityatekkali.edu.in` and its subdomains.
- Retrieved HTML is cleaned, split into searchable chunks, and stored with its source
  URL, category, retrieval time, and available last-modified metadata. Question and
  answer validation receives ranked evidence; the answer validator can cite only URLs
  present in the knowledge files or retrieved evidence.
- The refresh command reports inaccessible sources rather than fabricating content.
  To index PDFs, set the server-side `PDFTOTEXT_PATH` environment variable to a
  trusted `pdftotext` executable. Without it, PDF sources are retained as unavailable
  and are not treated as evidence.

WORKFLOW
- Students must be signed in to submit questions or answers.
- Questions are checked for AITAM/category relevance, not whether the answer is
  already known. Department abbreviations and alternate official names are allowed.
- New answers are checked for relevance and factual support using the knowledge files
  and retrieved official evidence. Unsupported or contradicted claims are rejected.
- Replies are checked against the original question, existing answer, and conversation.
  Polite acknowledgements and clarification requests do not need independent factual
  evidence. Replies are rejected if unrelated or inappropriate.
- API failures and invalid AI JSON return a retry error and do not save content.
- Public visitors see approved content only. Accepted submissions are published
  automatically; no new pending-review status is introduced.
- Public leaderboard totals include approved questions and answers only. Points are
  based on approved answers; approved questions asked break ties.

TRANSPORT AND PRIVACY
AI integrations use HTTPS with certificate verification. The source refresh uses
HTTPS with redirects disabled, a fixed official-domain allowlist, and bounded timeouts.
Submitted content is sent only to configured server-side AI providers; xAI requests
set `store=false`. Provider failures are shown as safe retry messages and raw provider
errors are not shown to users.

TESTS
Run `C:\xampp\php\php.exe tests\ai-validation-test.php` for deterministic validation
checks. Live Groq behavior requires an active `GROQ_API_KEY`; optional xAI checks
require an active `XAI_API_KEY`. Source retrieval requires the source-index migration
and a completed source refresh. Deterministic tests do not make live AI requests.
