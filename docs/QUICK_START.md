# Quick start

Use this path when PHP, Composer, MySQL, Node.js, and Redis are already available.

For the full Windows + WSL2 walkthrough, see [Local setup](LOCAL_SETUP.md).

## 1. Create the database

```sql
CREATE DATABASE IF NOT EXISTS reach_pulse CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

## 2. Configure and boot the backend

```powershell
cd backend
Copy-Item .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Edit `backend/.env` with your MySQL credentials before migrating.

Keep `SES_MOCK_MODE=true` until Amazon SES is configured.

## 3. Start the frontend

```powershell
cd frontend
npm install
npm run dev
```

## 4. Sign in

Open [http://localhost:5173](http://localhost:5173) and use a seeded local account:

| Role | Email | Password |
| --- | --- | --- |
| Super Admin | `admin@vistaran.com` | `Admin@123456` |
| Manager | `manager@vistaran.com` | `Manager@123456` |
| Employee | `vandanaba@vistaran.com` | `Employee@123456` |

These accounts are for local development after `php artisan migrate --seed`.

## 5. Optional workers

Campaign sending needs a queue worker and the scheduler:

```powershell
php artisan queue:work --tries=4
php artisan schedule:work
```

On Linux or WSL2, prefer `php artisan horizon` instead of `queue:work`.

## Next steps

- Follow the [User guide](USER_GUIDE.md) to import contacts and send a campaign
- Configure live delivery with [Amazon SES setup](AWS_SES_SETUP.md)
- Review [Roles and access](ROLES.md) before inviting a team
