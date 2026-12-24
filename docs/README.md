# Vistaran Reach Pulse documentation

This folder is the in-repo wiki for **Vistaran Reach Pulse**, the internal bulk email marketing and outreach platform. The main [README](../README.md) links here, and every guide below is written to stand on its own.

Start here, then open the guide that matches what you need.

## Start here

| Guide | What it covers |
| --- | --- |
| [Features](FEATURES.md) | One-line feature summary plus the full capability list |
| [Quick start](QUICK_START.md) | Shortest path to a running local app |
| [Local setup](LOCAL_SETUP.md) | Windows + WSL2 setup without Docker |
| [User guide](USER_GUIDE.md) | How to use each screen in the product |
| [Roles and access](ROLES.md) | Super Admin, Manager, and Employee permissions |
| [Architecture](ARCHITECTURE.md) | Frontend, API, queues, database, and SES flow |
| [Amazon SES setup](AWS_SES_SETUP.md) | Mock mode and production SES configuration |
| [Deployment](DEPLOYMENT.md) | Local runtime notes and Linux production deployment |
| [Agent API](AGENT_API.md) | API-key endpoints for tracking and contacts |
| [Security and compliance](SECURITY.md) | Auth, suppression, unsubscribe, and webhook controls |
| [Roadmap](ROADMAP.md) | Planned work that is not shipped yet |

## Product at a glance

- **Frontend:** React 18, TypeScript, Vite, Tailwind CSS
- **Backend:** Laravel 12, Sanctum, Horizon, Scheduler
- **Delivery:** Amazon SES v2, with mock mode for local development
- **Data:** MySQL 8, Redis queues

## Suggested reading order

1. [Features](FEATURES.md)
2. [Quick start](QUICK_START.md)
3. [User guide](USER_GUIDE.md)
4. [Amazon SES setup](AWS_SES_SETUP.md) before sending live mail
5. [Deployment](DEPLOYMENT.md) for production hosting
