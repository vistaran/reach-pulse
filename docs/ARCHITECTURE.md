# Architecture

Vistaran Reach Pulse is a React single-page app talking to a Laravel API. Campaign mail is queued and delivered through Amazon SES v2.

## Stack

| Layer | Technology |
| --- | --- |
| Frontend | React 18, TypeScript, Vite, Tailwind CSS, TanStack Query, React Router, Recharts, GrapesJS |
| Backend | Laravel 12, PHP 8.2+, Laravel Sanctum, Laravel Horizon, Laravel Scheduler |
| Database | MySQL 8 with normalized tables and indexes on campaign, SES message, event type, and timestamp columns |
| Queues / cache | Redis, with `predis` available for Windows PHP |
| Email | Amazon SES v2 (`aws/aws-sdk-php`), plus `SES_MOCK_MODE` for local development |

## Runtime flow

```mermaid
flowchart LR
  UI[React UI] --> API[Laravel API]
  API --> DB[(MySQL)]
  API --> Redis[(Redis)]
  Redis --> Horizon[Horizon / queue worker]
  Horizon --> SES[Amazon SES v2]
  SES --> SNS[SNS events]
  SNS --> API
  Recipients[Recipients] --> Track[Open / click / unsubscribe]
  Track --> API
```

## Main modules

- **Auth:** Sanctum tokens, role middleware, owner scoping
- **Campaigns:** draft, launch validation, recipient snapshot, queued send jobs
- **Templates:** GrapesJS HTML, merge fields, unsubscribe footer
- **Tracking:** open pixel, signed click redirects, public unsubscribe
- **Deliverability:** DNS health checks, SES identity sync, safety auto-pause
- **Webhooks:** signed SNS notifications for delivery, bounce, complaint, reject, open, and click
- **Agent API:** API-key access for tracking stats and contact writes

## Send pipeline

1. A user launches a draft campaign.
2. The API validates the sender, SES account, and eligible recipients.
3. Recipients are snapshotted with unique tracking tokens.
4. Jobs are queued with send-rate delays.
5. Each job personalizes the template, wraps links, adds the open pixel, and sends through SES or mock mode.
6. Webhooks and public tracking endpoints update campaign metrics.
7. Hard bounces, complaints, and unsubscribes enter the suppression list.

## Related guides

- [Local setup](LOCAL_SETUP.md)
- [Amazon SES setup](AWS_SES_SETUP.md)
- [Deployment](DEPLOYMENT.md)
- [Security and compliance](SECURITY.md)
