# Vistaran Mail - Architecture

## Overview
- **Frontend**: React 18, TypeScript, Vite, Tailwind CSS, TanStack Query, React Router, Recharts.
- **Backend**: Laravel 12, PHP 8.2+, Laravel Sanctum (token auth), Laravel Horizon (Redis queues), Laravel Scheduler.
- **Database**: MySQL 8.0 with normalized tables, foreign keys, and indexes on `campaign_id`, `ses_message_id`, `event_type`, and `occurred_at`.
- **Email Delivery**: Amazon SES v2 API (`aws/aws-sdk-php`) with explicit `MAIL_MODE=mock` support for local development without AWS credentials.
