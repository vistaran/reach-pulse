# Local setup (Windows + WSL2, no Docker)

This project runs natively on **Windows** (PHP, Composer, MySQL, Node.js, npm) with **Redis and Laravel Horizon running in WSL2 Ubuntu**. Docker is optional.

A shorter path is in [Quick start](QUICK_START.md).

## Architecture on Windows + WSL2

- **Frontend (React + Vite):** Windows PowerShell, `npm run dev` on `http://localhost:5173`
- **Backend API (Laravel 12):** Windows PowerShell, `php artisan serve` on `http://127.0.0.1:8000`
- **Database (MySQL):** Local Windows MySQL / WAMP on `127.0.0.1:3306`
- **Redis:** WSL2 Ubuntu, `redis-server` on `127.0.0.1:6379`
- **Queue worker / Horizon:**
  - **Option A (recommended):** `php artisan horizon` inside WSL2
  - **Option B:** `php artisan queue:work` in Windows PowerShell
- **Scheduler:** `php artisan schedule:work` in PowerShell or WSL2

Replace `<project>` below with your clone path.

## Step 1: Database and environment (Windows PowerShell)

1. Create the MySQL database:

   ```sql
   CREATE DATABASE IF NOT EXISTS reach_pulse CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. Configure backend environment:

   ```powershell
   cd <project>\backend
   Copy-Item .env.example .env
   ```

   Edit `backend\.env` to match your local MySQL credentials (`DB_USERNAME`, `DB_PASSWORD`).

3. Install PHP dependencies, generate a key, migrate, and seed:

   ```powershell
   composer install
   php artisan key:generate
   php artisan migrate --seed
   ```

4. Install frontend dependencies:

   ```powershell
   cd <project>\frontend
   npm install
   ```

## Step 2: Start Redis and Laravel Horizon (WSL2 Ubuntu)

1. Start Redis:

   ```bash
   sudo service redis-server start
   redis-cli ping
   # Expected output: PONG
   ```

2. Open the backend directory from WSL2. Example for a Windows path:

   ```bash
   cd /mnt/d/Development/vistaran-reach-pulse/backend
   ```

3. Start Horizon (requires PHP with `php-redis`, `php-mysql`, and `pcntl` in WSL2):

   ```bash
   php artisan horizon
   ```

   If PHP is not installed in WSL2 yet:

   ```bash
   sudo apt update && sudo apt install -y php8.3-cli php8.3-mysql php8.3-redis php8.3-mbstring php8.3-xml php8.3-curl
   ```

## Step 3: Start API, scheduler, and frontend (Windows PowerShell)

**Terminal 1 - Backend API**

```powershell
cd <project>\backend
php artisan serve --host=127.0.0.1 --port=8000
```

**Terminal 2 - Scheduler**

```powershell
cd <project>\backend
php artisan schedule:work
```

**Terminal 3 - Optional Windows queue worker** (only if Horizon is not running)

```powershell
cd <project>\backend
php artisan queue:work --tries=4
```

**Terminal 4 - React frontend**

```powershell
cd <project>\frontend
npm run dev
```

## Access the application

- **Frontend UI:** [http://localhost:5173](http://localhost:5173)
- **Backend API:** [http://127.0.0.1:8000](http://127.0.0.1:8000)
- **Horizon dashboard** (when Horizon is running): [http://127.0.0.1:8000/horizon](http://127.0.0.1:8000/horizon)

## Seeded local accounts

| Role | Email | Password |
| --- | --- | --- |
| Super Admin | `admin@vistaran.com` | `Admin@123456` |
| Manager | `manager@vistaran.com` | `Manager@123456` |
| Employee | `vandanaba@vistaran.com` | `Employee@123456` |

See [Deployment](DEPLOYMENT.md) for Redis client notes and production hosting.
