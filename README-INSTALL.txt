AITAM SLACK — QUESTION AND ANSWER MODERATION

CONFIGURATION
1. Copy `.env.example` to the project-root `.env` file.
2. Set `GROQ_API_KEY` once to up to four existing keys separated by commas, for example
   `GROQ_API_KEY=key1,key2,key3,key4`. Set `GROQ_MODEL` to an ID returned by
   `GET https://api.groq.com/openai/v1/models` for your key. The configured model is
   checked against Groq's model list before validation.
   Never commit `.env`, paste API keys into source code, or expose them to the browser.
3. Optional `GROQ_TIMEOUT_SECONDS` and `GROQ_CONNECT_TIMEOUT_SECONDS` values configure
   bounded request timeouts. Keys are tried sequentially after authentication,
   rate-limit, transient server, or network failures; a key's slot is logged, never
   its secret. Multiple keys may share the same account limits.
4. Question, answer, and reply validation use the centralized Groq Chat Completions
   client. Validation outcomes are ACCEPT, REJECT, or API_ERROR. Provider errors and
   invalid model responses fail closed with a retry message; they are not saved to a
   pending-review queue.
5. Run `C:\xampp\php\php.exe ai-validation-test.php` from the project root to test each
   configured key individually, model availability, and a short JSON completion. The
   script is CLI-only and prints status codes, never credentials or raw provider responses.

DATABASE
The application uses a local SQLite database at `database\aitamslack.sqlite`.
Run `C:\xampp\php\php.exe tools\create_sqlite_database.php` to recreate it from the
existing local XAMPP MySQL `aitamslack` database. The script copies tables and rows,
creates the official source-index tables, and replaces the local SQLite file.
The SQLite file is local-only and is ignored by Git.
For an existing MySQL installation, apply the dated SQL migrations in
`database\migrations` before deploying the corresponding application changes. For an
existing local SQLite database, apply
`database\migrations\2026_12_add_submission_idempotency_sqlite.sql` once with SQLite;
new SQLite copies include these columns after the MySQL migrations have been applied.

KNOWLEDGE RETRIEVAL
- All four existing files under `knowledge\` are loaded and checked on each request.
  Relevant passages are split into bounded chunks and ranked for each submission; the
  full files are not sent to the model.
- Run `C:\xampp\php\php.exe tools\refresh_college_sources.php` after setup and whenever
  you want to refresh indexed official pages. It reads URLs from those files, follows
  relevant department links from the official department listing, and only fetches
  HTTPS pages on `adityatekkali.edu.in` and its subdomains.
- Retrieved HTML is cleaned, split into searchable chunks, and stored with its source
  URL, category, retrieval time, and available last-modified metadata. Question and
  answer validation combines ranked file passages with available indexed evidence; the
  answer validator can cite only URLs present in the knowledge files or retrieved evidence.
- The refresh command reports inaccessible sources rather than fabricating content.
  To index PDFs, set the server-side `PDFTOTEXT_PATH` environment variable to a
  trusted `pdftotext` executable. Without it, PDF sources are retained as unavailable
  and are not treated as evidence.

WORKFLOW
- Students must be signed in to submit questions or answers.
- Questions are checked for AITAM/category relevance, not whether the answer is
  already known. Department abbreviations and alternate official names are allowed.
- New answers are checked for relevance and factual support using the knowledge files
  and retrieved official evidence. Relevant general guidance does not require a citation;
  unsupported or contradicted specific claims are rejected.
- Replies are checked against the original question, existing answer, and conversation.
  Polite acknowledgements and clarification requests do not need independent factual
  evidence. Replies are rejected if unrelated or inappropriate.
- API failures and invalid AI JSON return a retry error and do not save content.
- Answer and reply submission tokens are persisted uniquely so a retry after a lost
  response returns the existing saved content instead of creating a duplicate.
- Public visitors see approved content only. Accepted submissions are published
  automatically; no new pending-review status is introduced.
- Public leaderboard totals include approved questions and answers only. Points are
  based on approved answers; approved questions asked break ties.

TRANSPORT AND PRIVACY
AI integrations use HTTPS with certificate verification. The source refresh uses
HTTPS with redirects disabled, a fixed official-domain allowlist, and bounded timeouts.
Submitted content is sent only to the configured server-side Groq API. Provider failures
are shown as safe retry messages and raw provider errors are not shown to users.

TESTS
Run `C:\xampp\php\php.exe tests\ai-validation-test.php` for deterministic validation
checks. Live validation requires at least one active Groq API key and a model available
to that key. Source-index retrieval requires a
completed source refresh; file-based retrieval uses the four existing TXT files without
the source index. Deterministic tests do not make live AI requests.
