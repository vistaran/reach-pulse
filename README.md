# Vistaran Reach Pulse - Enterprise Bulk Email Marketing & Outreach Platform

Production-oriented internal bulk email marketing and outreach platform built with **Laravel 12**, **React + TypeScript + Vite**, **MySQL**, **Redis**, **Laravel Horizon**, and **Amazon SES v2**.

---

## Local Development Setup (Windows + WSL2 - No Docker Required)

This project is designed to run natively on **Windows** (PHP, Composer, MySQL, Node.js, npm) with **Redis and Laravel Horizon running in WSL2 Ubuntu**. Docker is completely optional.

### Architecture on Windows + WSL2
- **Frontend (React + Vite)**: Windows PowerShell (`npm run dev` on `http://localhost:5173`)
- **Backend API (Laravel 12)**: Windows PowerShell (`php artisan serve` on `http://127.0.0.1:8000`)
- **Database (MySQL)**: Locally installed Windows MySQL (WAMP / MySQL Server on `127.0.0.1:3306`)
- **Redis**: WSL2 Ubuntu (`redis-server` listening on `127.0.0.1:6379`)
- **Queue Worker / Horizon**:
  - **Option A (Recommended - Horizon in WSL2 Ubuntu)**: Runs `php artisan horizon` inside WSL2 against the Windows workspace (`/mnt/c/wamp64/www/bulk-emails-app/backend`).
  - **Option B (Windows Native Queue Worker)**: Runs `php artisan queue:work` directly in Windows PowerShell (works with both WSL2 Redis via `predis` or `QUEUE_CONNECTION=database`).
- **Scheduler**: Windows PowerShell (`php artisan schedule:work`) or WSL2.

---

### Step 1: Database & Environment Setup (Windows PowerShell)

1. Create the MySQL database `reach_pulse` in your local MySQL / phpMyAdmin:
   ```sql
   CREATE DATABASE IF NOT EXISTS reach_pulse CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
2. Configure backend environment:
   ```powershell
   cd C:\wamp64\www\bulk-emails-app\backend
   Copy-Item .env.example .env
   ```
   Edit `backend\.env` to match your local MySQL credentials (`DB_USERNAME`, `DB_PASSWORD`).
3. Install PHP dependencies, generate key, migrate, and seed:
   ```powershell
   composer install
   php artisan key:generate
   php artisan migrate --seed
   ```
4. Install frontend dependencies:
   ```powershell
   cd C:\wamp64\www\bulk-emails-app\frontend
   npm install
   ```

---

### Step 2: Start Redis & Laravel Horizon (WSL2 Ubuntu Terminal)

Open a **WSL2 Ubuntu** terminal:

1. Start Redis server:
   ```bash
   sudo service redis-server start
   redis-cli ping
   # Expected output: PONG
   ```
2. Navigate to the backend directory inside WSL2:
   ```bash
   cd /mnt/c/wamp64/www/bulk-emails-app/backend
   ```
3. Start Laravel Horizon (requires PHP + `php-redis` + `php-mysql` + `pcntl` in WSL2):
   ```bash
   php artisan horizon
   ```
   *(If you don't have PHP installed in WSL2 yet: `sudo apt update && sudo apt install -y php8.3-cli php8.3-mysql php8.3-redis php8.3-mbstring php8.3-xml php8.3-curl`)*

---

### Step 3: Start Backend API, Scheduler & Frontend (Windows PowerShell)

Open **Windows PowerShell** terminals:

- **Terminal 1 - Backend API:**
  ```powershell
  cd C:\wamp64\www\bulk-emails-app\backend
  php artisan serve --host=127.0.0.1 --port=8000
  ```

- **Terminal 2 - Laravel Scheduler (for scheduled campaigns):**
  ```powershell
  cd C:\wamp64\www\bulk-emails-app\backend
  php artisan schedule:work
  ```

- **Terminal 3 - Queue worker (required for AI generation and sending; Horizon is optional):**
  ```powershell
  cd C:\wamp64\www\bulk-emails-app\backend
  php artisan queue:work redis --sleep=1 --tries=3 --timeout=200
  ```
  WSL2 equivalent: `php artisan queue:work redis --sleep=1 --tries=3 --timeout=200` or `php artisan horizon`.

- **Terminal 4 - React Frontend:**
  ```powershell
  cd C:\wamp64\www\bulk-emails-app\frontend
  npm run dev
  ```

Access the application:
- **Frontend UI**: http://localhost:5173
- **Backend API**: http://127.0.0.1:8000
- **Horizon Dashboard** (when running in WSL2): http://127.0.0.1:8000/horizon

---

## Default Seeded Accounts
- **Super Admin**: `admin@vistaran.com` / `Admin@123456`
- **Manager**: `manager@vistaran.com` / `Manager@123456`
- **Employee**: `vandanaba@vistaran.com` / `Employee@123456`
