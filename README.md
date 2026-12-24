<div align="center">

<img src="docs/assets/banner.png" alt="Reach Pulse by Vistaran Tech" width="100%" />

# Reach Pulse by Vistaran Tech

**Enterprise bulk email marketing, outreach, and deliverability.**  
Launch personalized campaigns, track engagement, and protect sender reputation from one internal workspace.

[Documentation](docs/README.md)
·
[Quick start](docs/QUICK_START.md)
·
[Features](docs/FEATURES.md)
·
[User guide](docs/USER_GUIDE.md)

[![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)](https://www.php.net)
[![React](https://img.shields.io/badge/React-18-61DAFB?logo=react&logoColor=black)](https://react.dev)
[![TypeScript](https://img.shields.io/badge/TypeScript-5-3178C6?logo=typescript&logoColor=white)](https://www.typescriptlang.org)
[![Amazon SES](https://img.shields.io/badge/Amazon%20SES-v2-FF9900?logo=amazonaws&logoColor=white)](https://aws.amazon.com/ses/)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com)
[![Redis](https://img.shields.io/badge/Redis-Queues-DC382D?logo=redis&logoColor=white)](https://redis.io)
[![Docs](https://img.shields.io/badge/Docs-Wiki-0F172A)](docs/README.md)

</div>

<br />

<table>
  <tr>
    <td align="center"><strong>3 roles</strong><br />Super Admin, Manager, Employee</td>
    <td align="center"><strong>Queue-backed sends</strong><br />Horizon, rate limits, retries</td>
    <td align="center"><strong>Engagement tracking</strong><br />Opens, clicks, bounces, complaints</td>
    <td align="center"><strong>Compliance built in</strong><br />Suppression, unsubscribe, auto-pause</td>
  </tr>
</table>

---

## Why Reach Pulse

Reach Pulse is the internal platform for teams that need controlled outbound email: verified senders, opted-in contacts, live campaign analytics, and Amazon SES delivery with a local mock mode.

| Use case | How the product helps |
| --- | --- |
| **Sales outreach** | Import contacts, clone outreach templates, and send from assigned sender identities |
| **Marketing campaigns** | Target groups, personalize HTML, and monitor delivery, opens, and clicks |
| **Deliverability operations** | Check SPF / DKIM / DMARC, watch SES quota, and auto-pause unsafe campaigns |
| **Compliance** | Honor unsubscribes, suppress bounces and complaints, and skip blocked recipients |

---

## Feature summary

- **Authentication & access** — Sign in with email and password, with Super Admin, Manager, and Employee roles plus team-scoped data.
- **Dashboard** — Track sent, delivered, opens, and clicks with date filters, volume charts, SES health, and alerts.
- **Campaigns** — Create, launch, pause, cancel, and monitor bulk sends with queues, personalization, and safety auto-pause.
- **Contacts** — Search, add, CSV-import, and delete opted-in recipients while blocking suppressed emails.
- **Groups** — Organize contacts into lists and add or remove members for campaign targeting.
- **Templates** — Design HTML emails in a visual editor, then preview, clone, edit, or delete with merge variables.
- **Sender identities** — Verify Amazon SES senders, sync DKIM status, and enforce daily send limits.
- **Deliverability** — Check SPF, DKIM, DMARC, and MX health, then review and resolve reputation alerts.
- **Suppression & compliance** — Honor unsubscribes, one-click opt-out, and automatic bounce or complaint suppression.
- **Tracking & Amazon SES** — Record opens, clicks, deliveries, bounces, and complaints via SES v2, with a mock mode for local use.
- **Agent API** — Pull campaign stats and manage contacts through API-key authenticated endpoints.

The complete capability list lives in the [Features wiki](docs/FEATURES.md).

<details>
<summary><strong>Full feature list</strong></summary>

### Authentication & access
- Email and password login with Laravel Sanctum tokens
- Role-based access: **Super Admin**, **Manager**, and **Employee**
- Data scoping so employees see their own records, managers see their team, and super admins see everything
- Inactive or suspended accounts cannot sign in
- Session restore, logout, and rate-limited login

### Dashboard
- KPI cards for total sent, delivered, unique opens, and unique clicks
- Date range filters: today, yesterday, last 7 / 30 / 90 days
- Daily sending and delivery volume chart
- AWS SES health panel (account, region, mock vs live mode, 24h quota, max send rate)
- Active deliverability alerts
- Recent campaigns with active and scheduled counts
- Metrics scoped to the signed-in user's role

### Campaigns
- Create draft campaigns with name, sender, optional template, target groups, subject, and HTML body
- Launch, pause, and cancel campaigns
- Live campaign list and per-campaign analytics (sent, delivered, opens, clicks, bounces, complaints, unsubscribes, rates)
- Per-recipient status with open and click counts
- Queue-based sending with batching and send-rate delays
- Recipient snapshot using opted-in, non-suppressed contacts
- Merge-field personalization at send time
- Safety auto-pause when hard-bounce or complaint rates exceed thresholds
- Sender daily send limits
- Backend scheduling for campaigns with a `scheduled_at` time (scheduler runs every minute)

### Contacts
- Contact list with search by email, name, or company
- Add contacts with name, company, and optional group
- CSV import with import / duplicate / invalid / suppressed report
- Delete contacts
- Opt-in consent recorded on create and import
- Suppressed emails are stored as unsubscribed

### Groups
- Create contact groups (lists) with name and description
- View group contact counts
- Add and remove members
- Delete groups

### Templates
- Visual HTML email editor (GrapesJS newsletter preset)
- Create, edit, preview, clone, and delete templates
- Copy merge variables: `{{first_name}}`, `{{last_name}}`, `{{email}}`, `{{company}}`, `{{job_title}}`, `{{website}}`, `{{unsubscribe_url}}`
- Fallback tokens such as `{{first_name | default: "there"}}`
- Seeded outreach, follow-up, marketing, and onboarding templates
- Published templates are visible across the team; users can clone them into drafts

### Sender identities
- List sender display name, email, reply-to, SES verification, DKIM, and daily usage
- Add a sender and start Amazon SES verification (Super Admin and Manager)
- Sync verification and DKIM status from SES
- Delete senders (Super Admin)
- Employees can only view and send from assigned senders

### Deliverability
- Sending-domain health score
- SPF, DKIM, and DMARC status
- On-demand DNS checks for SPF, DMARC, and MX
- Deliverability alerts, including complaint events and campaign auto-pauses
- Mark alerts as resolved

### Suppression & compliance
- Active suppression list for hard bounces, complaints, unsubscribes, and manual entries
- Manually add emails to the suppression list
- Remove suppressions (Super Admin)
- Recipients can unsubscribe from a campaign link or one-click unsubscribe
- Unsubscribe footer is added automatically when a template omits `{{unsubscribe_url}}`
- `List-Unsubscribe` and `List-Unsubscribe-Post` headers on live SES sends
- Campaigns skip suppressed recipients at send time

### Tracking & Amazon SES
- Open tracking via a 1x1 pixel
- HMAC-signed click tracking with redirect to the original URL
- Amazon SES v2 sending
- SES SNS webhooks for delivery, bounce, complaint, reject, open, and click events
- Hard bounces and complaints are added to suppression automatically
- Mock mail mode (`SES_MOCK_MODE`) for local development without AWS credentials
- Super Admin SES settings page: account, region, configuration set, sending status, quota, and quota sync
- Laravel Horizon dashboard for queue monitoring

### Agent API
- API-key authenticated endpoints for tracking KPIs and campaign stats
- Search contacts, add a contact, bulk-add up to 500 contacts, and add contacts to a group

</details>

---

## Architecture

```mermaid
flowchart LR
  UI[React UI] --> API[Laravel API]
  API --> DB[(MySQL)]
  API --> Redis[(Redis)]
  Redis --> Worker[Horizon / queue worker]
  Worker --> SES[Amazon SES v2]
  SES --> SNS[SNS webhooks]
  SNS --> API
  Recipients[Recipients] --> Track[Open / click / unsubscribe]
  Track --> API
```

| Layer | Stack |
| --- | --- |
| Frontend | React 18, TypeScript, Vite, Tailwind CSS, TanStack Query, Recharts, GrapesJS |
| Backend | Laravel 12, Sanctum, Horizon, Scheduler |
| Data | MySQL 8, Redis |
| Delivery | Amazon SES v2, with `SES_MOCK_MODE` for local development |

More detail: [Architecture wiki](docs/ARCHITECTURE.md)

---

## Quick start

```powershell
# Backend
cd backend
Copy-Item .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000

# Frontend
cd frontend
npm install
npm run dev
```

Then open [http://localhost:5173](http://localhost:5173).

- **Terminal 3 - Queue worker (required for AI generation and sending; Horizon is optional):**
  ```powershell
  cd backend
  php artisan queue:work redis --sleep=1 --tries=3 --timeout=200
  ```
  WSL2 equivalent: `php artisan queue:work redis --sleep=1 --tries=3 --timeout=200` or `php artisan horizon`.

Campaign sending also needs Redis plus a queue worker and the scheduler. Full steps: [Quick start](docs/QUICK_START.md) · [Local setup](docs/LOCAL_SETUP.md)

### Local demo accounts

| Role | Email | Password |
| --- | --- | --- |
| Super Admin | `admin@vistaran.com` | `Admin@123456` |
| Manager | `manager@vistaran.com` | `Manager@123456` |
| Employee | `employee@vistaran.com` | `Employee@123456` |

These accounts are created by `php artisan migrate --seed` for local development. Rotate them before any shared deployment.

---

## Documentation wiki

| Guide | Description |
| --- | --- |
| [Wiki home](docs/README.md) | Documentation index |
| [Features](docs/FEATURES.md) | Summary and full feature list |
| [User guide](docs/USER_GUIDE.md) | Screen-by-screen product walkthrough |
| [Roles and access](docs/ROLES.md) | What each role can see and do |
| [Quick start](docs/QUICK_START.md) | Shortest local boot path |
| [Local setup](docs/LOCAL_SETUP.md) | Windows + WSL2 setup without Docker |
| [Amazon SES setup](docs/AWS_SES_SETUP.md) | Mock mode and production SES |
| [Deployment](docs/DEPLOYMENT.md) | Linux production hosting |
| [Agent API](docs/AGENT_API.md) | Tracking and contact integration endpoints |
| [Security and compliance](docs/SECURITY.md) | Auth, suppression, unsubscribe, webhooks |
| [Roadmap](docs/ROADMAP.md) | Planned work that is not shipped yet |

---

## Security highlights

- Sanctum authentication with role and ownership scoping
- Suppression list for bounces, complaints, unsubscribes, and manual blocks
- Signed click tracking and public unsubscribe with one-click headers
- SNS webhook signature checks for SES events
- Campaign auto-pause on critical bounce or complaint rates

Read the [Security wiki](docs/SECURITY.md) before sending live mail.

---

## Project layout

```text
vistaran-reach-pulse/
├── frontend/          React + TypeScript app
├── backend/           Laravel 12 API, jobs, and SES services
├── docs/              Product wiki and setup guides
└── README.md
```

---

<div align="center">

**Reach Pulse by Vistaran Tech** · Internal outreach platform  

[Browse the wiki](docs/README.md) · [Configure Amazon SES](docs/AWS_SES_SETUP.md)

</div>
