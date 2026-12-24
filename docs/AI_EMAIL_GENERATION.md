# AI personalised email generation

This feature researches each company in a campaign, writes one draft per contact, and sends only the drafts a person approves. Approved drafts use the existing `SendCampaignEmailJob` and Amazon SES path, including open, click, bounce, complaint, and unsubscribe tracking.

API keys stay in Laravel. The React app only sees whether a provider is configured.

## Configure

Add the values to `backend/.env`. Empty keys disable that integration.

```env
AI_DEFAULT_PROVIDER=deepseek
AI_RESEARCH_PROVIDER=deepseek
AI_WRITING_PROVIDER=deepseek
AI_REVIEW_PROVIDER=deepseek
AI_FALLBACK_PROVIDER=

DEEPSEEK_API_KEY=
DEEPSEEK_MODEL=deepseek-chat
DEEPSEEK_BASE_URL=https://api.deepseek.com

GEMINI_API_KEY=
GEMINI_MODEL=gemini-2.0-flash

FIRECRAWL_BASE_URL=https://firecrawl.vistaran.com
FIRECRAWL_API_KEY=
FIRECRAWL_API_VERSION=v1

SEARXNG_BASE_URL=

AI_MAX_SEARCH_QUERIES=3
AI_MAX_PAGES=6
AI_MAX_CRAWL_DEPTH=2
AI_MAX_CONTENT_CHARS=12000
AI_MAX_RETRIES=2
AI_MAX_CONCURRENT_JOBS=3
AI_MAX_TOKENS=120000
AI_RESEARCH_CACHE_HOURS=168
AI_COST_LIMIT_USD=25
AI_REQUESTS_PER_MINUTE=30
AI_COMPANY_DESCRIPTION=
AI_PRODUCTS_AND_SERVICES=
AI_VALUE_PROPOSITION=
```

Firecrawl is the existing server at the URL above. This app calls its REST API. It does not deploy or configure another Firecrawl instance. Set `FIRECRAWL_API_VERSION` to the version that server exposes (`v1` by default). If that deployment requires a key, set `FIRECRAWL_API_KEY`. The same values can be saved from **AI Settings**. A blank key field keeps the saved key.

SearXNG is optional. Leave `SEARXNG_BASE_URL` empty and company research still runs from the contact website. When it is set, the app calls `GET {SEARXNG_BASE_URL}/search?q=&format=json`. That SearXNG instance must allow JSON output.

Gemini is optional. It is used only when `GEMINI_API_KEY` is saved. A consumer Gemini subscription is not an API key.

Administrators can store the company description, products, and value proposition. The writer is instructed to mention only those services.

## Queue workers

Generation does not send mail. A Redis worker must be running. `AI_MAX_CONCURRENT_JOBS` is the number of worker processes to start. Each process handles one research or writing job at a time.

Windows PowerShell, from `backend`:

```powershell
php artisan queue:work redis --sleep=1 --tries=3 --timeout=200
```

WSL2 Ubuntu, from the same project:

```bash
php artisan queue:work redis --sleep=1 --tries=3 --timeout=200
```

Horizon remains optional. On WSL2 you can use `php artisan horizon` instead of `queue:work`. Horizon is not required on Windows.

## What people do

1. Create a campaign and select a contact group.
2. Enable **Generate personalised emails using AI**.
3. Open the AI drafts screen and click **Generate**.
4. Review each draft. Edit, regenerate, reject, skip, or approve.
5. Approve queues that one email through the existing SES sender, reply-to address, suppression check, and unsubscribe footer.

Bulk approve asks for confirmation and only queues drafts whose quality review status is `approved`. An AI review status of approved never sends by itself.

Company research is cached by normalised domain. A later contact at the same company reuses recent research and still gets a separate email.

## Tests

Automated tests fake Firecrawl, SearXNG, DeepSeek, and Gemini. They do not call those services.

```powershell
cd backend
php artisan test
```
