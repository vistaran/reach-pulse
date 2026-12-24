# Development Progress

## Completed Modules
- **Native Windows + WSL2 Support (Docker Optional)**: Configured `backend/composer.json` with `predis/predis`, updated `backend/.env.example` for local Windows MySQL + WSL2 Redis (`127.0.0.1:6379`), added `HorizonServiceProvider`, and documented separate PowerShell and WSL2 startup commands in `README.md` and `docs/DEPLOYMENT.md`.
- **Database Architecture**: Cleaned up duplicate migrations and standardized 7 normalized migrations (`0001_01_01_000000` through `0001_01_01_000006`) including Laravel `jobs`/`failed_jobs`/`cache`/`sessions` tables.
- **Backend API & Services**: Laravel Sanctum auth, RBAC middleware, `SesService` (AWS SDK v2 + explicit mock mode), `DnsHealthService` (SPF/DKIM/DMARC/MX checks), `CampaignSendingService`, `SendCampaignEmailJob`, `SesWebhookController`, and `PublicTrackingController`.
- **Frontend Application**: React + TypeScript + Tailwind CSS + Recharts + GrapesJS email template editor (`tsc -b && vite build` verified).
- **Automated Tests**: Added PHPUnit feature tests (`AuthAndRbacTest`, `CampaignAndSuppressionTest`) running with in-memory SQLite and `SES_MOCK_MODE=true`.

## Next Steps
- Configure your local MySQL password in `backend/.env` and run `php artisan migrate --seed`.
- Start Redis and a queue worker. Horizon in WSL2 is optional. On Windows, `php artisan queue:work redis --sleep=1 --tries=3 --timeout=200` is enough.
- Run `php artisan serve` and `npm run dev`.

## AI personalised drafts
- Added provider-independent DeepSeek and optional Gemini clients, Firecrawl and optional SearXNG research, per-contact drafts, human approval, and sending through the existing Amazon SES job.
- Configuration and the Firecrawl connection test live under AI Settings. Setup steps are in `docs/AI_EMAIL_GENERATION.md`.
- Generation stays on the Redis queue. One failed contact does not stop the campaign, and unapproved drafts are not sent.
