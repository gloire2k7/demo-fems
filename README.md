# FEMS — Fire Extinguisher Management System

A web application for managing fire extinguisher inventory, orders, inspections, servicing and compliance across client companies and their sites.

| Layer | Technology |
|---|---|
| Frontend | Angular 21 (standalone components), Tailwind CSS 4 |
| Backend | PHP 8.1+ (custom MVC, no framework), PDO |
| Database | MariaDB 10.6+ / MySQL 8 |
| Auth | PHP sessions + permission catalog (`config/permissions_catalog.php`) |

---

## Quick start (Docker — recommended)

Requirements: Docker Desktop.

```bash
docker compose up --build
```

The first start builds the API image, creates the database, runs every migration and loads demo data. Then open:

| What | URL |
|---|---|
| App (Angular) | http://localhost:4200 |
| API health check | http://localhost:8000/api/health |
| Database browser (Adminer) | http://localhost:8080 (server `db`, user `fems`, password `fems`, database `fems_db`) |

### Demo accounts

| Role | Email | Password |
|---|---|---|
| Super Admin | `superadmin@fems.com` | `SuperAdmin@123` |
| Admin | `admin@fems.test` | `Admin@12345` |
| Inspector | `inspector@fems.test` | `Inspector@12345` |
| Client | `client@fems.test` | `Client@12345` |

The demo data also includes product prices, 36 units in warehouse stock, and a client site with 5 installed units (one due soon, one expired, one needing a refill).

### Emails during local testing

By default `MAIL_DRIVER=log`: no email is sent. Every email (registration OTP codes, password-reset codes, generated passwords) is written to **`logs/mail.log`** instead:

```bash
tail -f logs/mail.log
```

### Useful commands

```bash
docker compose logs -f api                              # API / PHP errors
docker compose exec api php database/migrate.php --status
docker compose down                                     # stop (data is kept)
docker compose down -v                                  # stop and wipe the database
SEED_DEMO=false docker compose up                       # start without demo data
```

---

## Manual setup (without Docker)

Requirements: PHP 8.1+ with `pdo_mysql`, `gd`, `zip`, `curl`, `mbstring`; MariaDB or MySQL; Node.js 20+.

```bash
# 1. Configure
cp .env.example .env          # set DB_* credentials (APP_ENV=local for development)

# 2. Database: creates the DB if needed, loads schema.sql, runs all migrations
php database/migrate.php --seed   # drop --seed to skip demo data

# 3. API (terminal 1)
php -S 127.0.0.1:8000 index.php

# 4. Frontend (terminal 2)
cd front
npm install
npm start                     # http://localhost:4200
```

The Angular dev server proxies `/api` and `/uploads` to `localhost:8000` (`front/proxy.conf.json`), so there are no CORS issues in development.

---

## Configuration

All settings come from environment variables or a `.env` file in the project root. See [`.env.example`](.env.example) for every option.

| Variable | Purpose |
|---|---|
| `APP_ENV` | `local` or `production`. **Unset means production**: error details are hidden. |
| `APP_URL` | Public URL of the frontend, used in email links and QR codes |
| `CORS_ORIGINS` | Extra allowed origins, comma separated |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Database connection |
| `SUPERADMIN_EMAIL`, `SUPERADMIN_PASSWORD` | Initial Super Admin, created once on a fresh database |
| `MAIL_DRIVER` | `log` (write to `logs/mail.log`) or `smtp` |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | SMTP (STARTTLS). For Gmail use an App Password. |
| `AI_API_KEY`, `AI_API_URL`, `AI_MODEL` | Assistant backend (any OpenAI-compatible API; Groq by default). Empty key uses built-in offline replies. |
| `RATE_LIMIT_MAX_ATTEMPTS`, `RATE_LIMIT_WINDOW_MINUTES` | Brute-force protection for login and OTP codes |

Existing servers that still have a hand-written `config/database.php` / `config/app.php` keep working: those files are loaded first if present.

---

## Database migrations

`php database/migrate.php` is the single entry point. It records applied migrations in `schema_migrations`, so every migration runs exactly once and re-running it is always safe.

| Command | Effect |
|---|---|
| `php database/migrate.php` | Apply pending migrations (loads `schema.sql` on an empty DB) |
| `php database/migrate.php --status` | List applied / pending migrations |
| `php database/migrate.php --seed` | Also load demo data (refused when `APP_ENV=production`) |
| `php database/migrate.php --baseline` | **Existing database set up by hand:** mark `schema.sql`–`migrate_v13` as applied, then apply only newer ones |

Upgrading an existing server: back up the database, then run `php database/migrate.php --baseline`.

Migrations can only be run from the command line. They are blocked over HTTP.

To add a migration, create `database/migrate_vNN.php` (idempotent, CLI-only) and append it to the list in `database/migrate.php`.

---

## Tests

```bash
cd front
npx ng test --watch=false     # unit tests (Vitest)
npx ng build                  # production build -> front/dist/FEM
```

---

## Production checklist

- Set `APP_ENV=production`, `APP_DEBUG=false`, and the correct `APP_URL` and `CORS_ORIGINS`.
- Set real `SMTP_*` credentials with `MAIL_DRIVER=smtp`.
- Use a strong `SUPERADMIN_PASSWORD` before the first migration, or change it right after the first sign-in.
- Serve over HTTPS. The session cookie is marked `Secure` automatically behind HTTPS, including `X-Forwarded-Proto`.
- Apache: `AllowOverride All` so the root `.htaccess` applies. It blocks `.env`, source folders, migrations and logs, and stops PHP from running in `uploads/`.
- Make `logs/` and `uploads/` writable by the web server.
- Build the frontend (`npx ng build`) and serve `front/dist/FEM/browser` so `/api` and `/uploads` reach the PHP app on the same origin.

---

## User roles

Access is **permission-driven**: every feature maps to a key in `config/permissions_catalog.php`, managed by a Super Admin on the Access Control page. Roles only supply the default bundle.

| Role | Default access |
|---|---|
| **Super Admin** | Everything, including user and permission management and activity logs |
| **Admin** | Clients, inventory, pricing, orders, inspections, inspectors, refills, reports |
| **Inspector** | Assigned and mandatory inspections, own reports |
| **Company User (client)** | Own units and sites, ordering, service requests, own reports |

Client self-registration flow: sign up, verify the email OTP, an admin approves, then the sign-in password is emailed.

---

## Core modules

- **Inventory**: units tracked by serial number with a QR code. The code opens `/unit/:id`, which routes staff to the inventory view and clients to their own unit view. Labels are PDFs.
- **Orders**: the client places an order, then an admin grants it (fully or partially; stock is allocated atomically and a remainder order is created), then it is delivered and the client confirms.
- **Inspections and compliance**: assigned inspections, recurring mandatory inspections per client, compliance alerts.
- **Service requests**: refill, maintenance and inspection requests, scheduled and completed by inspectors.
- **Locations**: client sites with GPS, and units assigned to sites.
- **Reports**: PDF/CSV reports. Staff get system-wide reports. Clients get compliance, equipment-register and order reports scoped to their own company.
- **Notifications and activity log**: in-app notifications; every significant action is written to `audit_logs`.
- **AI assistant**: `/assistant`, backed by `POST /api/ai/chat`.

---

## Project structure

```
├── index.php                 # API front controller (CORS, sessions, error handling)
├── config/
│   ├── bootstrap.php         # env loading, Database class, app settings
│   └── permissions_catalog.php
├── Core/                     # Router, base Controller & Model
├── controllers/  models/  middleware/  helpers/
├── routes/api.php            # all API routes
├── database/
│   ├── migrate.php           # migration runner (use this)
│   ├── schema.sql, migrate_v*.php
│   └── seed_demo.php
├── docker/  docker-compose.yml
├── logs/  uploads/           # runtime files (gitignored)
└── front/                    # Angular app
```

---

## API overview

All endpoints are under `/api/` and return JSON. `GET /api/health` reports API and database status.

| Area | Key endpoints |
|---|---|
| Auth | `POST /login`, `POST /logout`, `GET /me`, `POST /register`, `POST /register/verify`, `POST /forgot-password`, `POST /reset-password` |
| Users & access | `GET/POST /users`, `PUT /users/{id}`, `PUT /users/{id}/approve`, `GET /permissions/catalog` |
| Clients | `GET/POST /clients`, `GET/PUT/DELETE /clients/{id}` |
| Locations | `GET/POST /locations`, `POST/DELETE /locations/{id}/units` |
| Extinguishers | `GET/POST /extinguishers`, `POST /extinguishers/bulk`, `GET /extinguishers/stock` |
| Pricing | `GET/PUT /product-prices` |
| Orders | `GET/POST /orders`, `PUT /orders/{id}/grant`, `PUT /orders/{id}/confirm`, `PUT /orders/{id}/deliver` |
| Service | `GET/POST /service-requests`, `PUT /service-requests/{id}/schedule`, `PUT /service-requests/{id}/mark-done` |
| Inspections | `GET/POST /inspection-assignments`, `GET/POST /mandatory-inspections/*` |
| Reports | `GET/POST /reports`, `GET /reports/export-zip`, `GET /compliance/alerts` |
| Logs & notifications | `GET /activity-logs`, `GET /notifications`, `PUT /notifications/read-all` |
| AI | `POST /ai/chat` |

Rate-limited endpoints (login, OTP verification, password reset) return **429** after too many failed attempts.
