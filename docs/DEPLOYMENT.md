# Deployment & Environment Guide

## 1. Local Development (Windows + WSL2 Ubuntu)
See [README.md](../README.md) for full Windows PowerShell + WSL2 Ubuntu startup instructions without Docker.

### Why `REDIS_CLIENT=predis`?
Windows PHP builds (including WAMP) often do not ship with the compiled `php_redis.dll` extension. Including `predis/predis` in `composer.json` allows Windows PHP (`php artisan serve`, `php artisan queue:work`, `php artisan schedule:work`) to communicate seamlessly with Redis running in WSL2 Ubuntu over `127.0.0.1:6379`.

### Running Horizon in WSL2 Ubuntu
Laravel Horizon uses PHP's `pcntl` process-control extension, which is Linux-only. Running `php artisan horizon` inside WSL2 Ubuntu against `/mnt/c/wamp64/www/bulk-emails-app/backend` lets you use Horizon natively alongside your Windows MySQL and Windows-hosted Laravel API.

If WSL2 PHP needs to connect to Windows MySQL and `127.0.0.1` is isolated in your WSL2 network mode, set `DB_HOST` in WSL2 or enable mirrored networking (`networkingMode=mirrored` in `%USERPROFILE%\.wslconfig`), or run `php artisan queue:work` directly in Windows PowerShell.

## 2. Production Deployment (Linux Server)
1. Provision Ubuntu 22.04/24.04 with Nginx, PHP 8.3-FPM (`pdo_mysql`, `redis`, `pcntl`, `mbstring`, `xml`, `curl`), MySQL 8, Redis 7, and Supervisor.
2. Build frontend static assets:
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
4. Configure Supervisor to keep `php artisan horizon` and `php artisan schedule:work` running continuously.
5. Set `SES_MOCK_MODE=false`, configure AWS SES v2 credentials/IAM role, and point SNS Event Destinations to `https://your-domain.com/api/webhooks/ses`.
