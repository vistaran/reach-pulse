# Security and compliance

Reach Pulse is built for internal outreach teams that need authenticated access, suppression handling, and recipient opt-out.

## Authentication

- Login uses email and password with Laravel Sanctum bearer tokens
- Login is rate limited
- Inactive or suspended users cannot sign in
- Successful logins are written to the audit log
- API routes, except public tracking, unsubscribe, login, SES webhooks, and the Agent API, require a valid session token

## Authorization

- Super Admin, Manager, and Employee roles
- Record access is limited by owner and manager relationships
- SES settings, sender deletion, and suppression removal are Super Admin actions
- Horizon is open in the local environment and limited to Super Admins otherwise

See [Roles and access](ROLES.md).

## Recipient protection

- Campaigns send only to active, opted-in, non-suppressed contacts
- CSV import and contact create skip or flag suppressed emails
- Hard bounces and complaints are added to the suppression list
- Recipients can unsubscribe from a link or with one-click unsubscribe
- Templates that omit `{{unsubscribe_url}}` receive an automatic unsubscribe footer
- Live SES sends include `List-Unsubscribe` and `List-Unsubscribe-Post` headers

## Tracking and webhooks

- Open tracking uses a per-recipient token
- Click redirects are HMAC-signed
- SES SNS webhooks verify the message signature
- Set `AWS_SNS_TOPIC_ARN` in production so only the expected topic is accepted

## Sending safety

- Sender identities must be active and SES-verified before launch
- Sender daily limits pause a campaign when the cap is reached
- After at least 20 sends, a campaign auto-pauses if hard bounces reach 5% or complaints reach 0.1%
- Transient SES errors retry with backoff

## Secrets

- Keep `APP_KEY`, database credentials, AWS keys, and `AGENT_API_KEY` in environment files
- SES keys stored on the account record are encrypted
- Use `SES_MOCK_MODE=true` for local development without AWS credentials
- Change seeded local passwords before any shared or production deployment

## Operational notes

- Public tracking and unsubscribe URLs are unauthenticated by design and keyed by recipient tokens
- The Agent API can read tracking data and write contacts; treat `AGENT_API_KEY` as a secret
- Review suppression and complaint alerts before resuming a paused campaign
