# Features

Vistaran Reach Pulse is an internal bulk email marketing and outreach platform. This page lists what the product currently ships.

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

## Full feature list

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

See [Agent API](AGENT_API.md) for request details.
