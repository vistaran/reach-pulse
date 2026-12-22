# Deployment and environment guide

## 1. Local development (Windows + WSL2 Ubuntu)

See [Local setup](LOCAL_SETUP.md) for the full Windows PowerShell + WSL2 startup guide. The short version is in [Quick start](QUICK_START.md).

### Why `REDIS_CLIENT=predis`?

Windows PHP builds, including WAMP, often do not ship with `php_redis.dll`. `predis/predis` lets Windows PHP talk to Redis in WSL2 over `127.0.0.1:6379`.

### Running Horizon in WSL2 Ubuntu

Laravel Horizon needs the Linux-only `pcntl` extension. Run `php artisan horizon` inside WSL2 against the backend directory.

If WSL2 cannot reach Windows MySQL on `127.0.0.1`, set `DB_HOST` for the WSL2 process, enable mirrored networking in `%USERPROFILE%\.wslconfig`, or run `php artisan queue:work` in Windows PowerShell.

## 2. Production deployment (Linux server)

1. Provision Ubuntu 22.04 or 24.04 with Nginx, PHP 8.3-FPM (`pdo_mysql`, `redis`, `pcntl`, `mbstring`, `xml`, `curl`), MySQL 8, Redis 7, and Supervisor.

2. Build frontend assets:

   ```bash
   cd frontend && npm ci && npm run build
   ```

3. Install backend dependencies and optimize Laravel:

   ```bash
   cd backend
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   ```

4. Keep `php artisan horizon` and `php artisan schedule:work` running under Supervisor.

5. Set `SES_MOCK_MODE=false`, configure AWS credentials or an IAM role, set `AWS_SNS_TOPIC_ARN`, and point SNS event destinations to `https://your-domain.com/api/webhooks/ses`.

6. Serve the frontend build behind HTTPS and set `FRONTEND_URL` plus `CORS_ALLOWED_ORIGINS` to the public app origin.

7. Change seeded passwords, set a strong `AGENT_API_KEY`, and confirm queue workers are processing campaigns.

## 3. Production checklist

- [ ] HTTPS on the app and API
- [ ] `APP_DEBUG=false` and a unique `APP_KEY`
- [ ] SES domain, DKIM, SPF, and DMARC verified
- [ ] SNS webhook reachable and signature checks enabled
- [ ] Horizon and scheduler running
- [ ] Database backups enabled
- [ ] Seeded local passwords rotated

Related: [Amazon SES setup](AWS_SES_SETUP.md) · [Security and compliance](SECURITY.md)
