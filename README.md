# simpleLawyer

Multi-tenant **law firm / case management** system: matters, clients, time tracking,
invoicing, trust accounting, documents, tasks and reporting — with firm-level data
isolation and role-based access.

A Laravel monolith with an Inertia + React SPA. There is no separate API; every page
is server-rendered through Inertia.

## Stack

| Layer | Choice |
| --- | --- |
| Backend | Laravel `^13.0`, PHP `^8.4` |
| Frontend | React 18, Inertia 2, TypeScript (strict), Tailwind 3.4, Radix/shadcn |
| Build | Vite 5, `laravel-vite-plugin` |
| Database | **MySQL 8** (MariaDB works for local dev) |
| Auth | Email/password + TOTP two-factor (`pragmarx/google2fa`), Sanctum |
| Permissions | Spatie `laravel-permission` (per-firm role rows) |
| PDF | `barryvdh/laravel-dompdf` |

> The requirements documents (`software requirments.md`, `tech req.md`) describe a
> PostgreSQL target with Row-Level Security. **The running application is MySQL** and
> tenant isolation is enforced in application code via the `BelongsToFirm` global
> scope. Migrations keep their `pgsql` branches for a future move.

## Requirements

- PHP 8.4 with `pdo_mysql`, `mbstring`, `xml`, `bcmath`, `curl`, `zip`, `gd`
- Composer 2
- Node 22 (Node 20 is EOL)
- MySQL 8 or MariaDB 10.11+

## Setup

```bash
composer setup     # composer install + .env + key + migrate + npm install + npm run build
composer dev       # serve + queue:listen + pail + vite (all four, needs concurrently)
```

### Database (one set of credentials everywhere)

Local, CI and `phpunit.xml` all use the same database so `composer test` works
out of the box. Create the databases and user once:

```sql
CREATE DATABASE simplelaw CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE simplelaw_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'simplelaw'@'localhost' IDENTIFIED BY 'simplelaw_pass';
GRANT ALL PRIVILEGES ON simplelaw.*     TO 'simplelaw'@'localhost';
GRANT ALL PRIVILEGES ON simplelaw_test.* TO 'simplelaw'@'localhost';
FLUSH PRIVILEGES;
```

`.env.example` already points at these, so `composer setup` picks them up.

## Testing

```bash
composer test                            # config:clear + php artisan test
php artisan test --filter=InvoiceTest    # one file
php artisan test --filter=SecurityRegressionTest
php artisan test --parallel              # what CI runs
```

`tests/Feature/SecurityRegressionTest.php` is the real security coverage
(SL-01 → SL-26): tenant isolation, permission gates, 2FA, rate limiting, mass assignment.

## Code style

```bash
vendor/bin/pint --test   # check (also enforced in CI)
vendor/bin/pint          # fix
```

## Architecture notes

- **Tenancy:** every tenant model uses `App\Models\Concerns\BelongsToFirm`, which adds a
  global `firm_id` scope and stamps `firm_id` on create. `TenantContext` is populated by
  the `set.tenant` middleware. Reads/writes outside the current firm fail closed.
- **Roles:** only `super_admin` (platform), `firm_admin` (whole firm) and `staff`
  (assigned matters only). The only permissions are `view_finances` / `manage_finances`.
- **Money is recalculated server-side** in `InvoiceController` / `TimeController`;
  client-sent line totals are never trusted. Locked or billed time entries are immutable.
- **Invoices, payments and trust entries are append-only.**
- **Scheduled work** (`routes/console.php`) needs a cron entry on the server:
  `* * * * * php /path/to/artisan schedule:run`

## CI / deploy

`.github/workflows/ci-cd.yml` runs on pushes to `main` and `v2` and on PRs to `main`.

1. **ci** — Pint, `npm run build`, migrate + test against a MySQL 8 service container,
   then uploads `public/build` as the `build-assets` artifact.
2. **deploy** (push to `main` only) — downloads that artifact and SCPs it to the host,
   then SSHes in for `git reset --hard`, `composer install --no-dev`, `artisan migrate`,
   cache rebuild and a health check.

Production assets are therefore **built once in CI**; the host never runs `npm`.

## Useful commands

```bash
composer setup / composer dev / composer test
npm run build | npm run dev | npm run typecheck | npm run lint
php artisan migrate:fresh --seed     # reset local DB
php artisan test --parallel
```
