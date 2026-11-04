# AGENTS.md — simpleLawyer

## Stack (verify via manifests, not prose)
- **Backend:** Laravel `^13.0` PHP `^8.4` runtime (`composer.json:9` allows `^8.3`; CI and prod both run 8.4), Inertia `*` + Ziggy `*`, Sanctum, Scout/Meilisearch, Horizon/Reverb/Octane (installed but **not running** — no jobs/events/broadcasting exist yet), DomPDF `^3.0`, `spatie/permission+activitylog+multitenancy+medialibrary+csp+health`, `pragmarx/google2fa ^8.0`
- **Frontend:** React `18.3` + `@inertiajs/react ^2.0` (`package.json:14`), TS `5.8` `strict:true` (`tsconfig.json:14`), Vite `5.4` + `laravel-vite-plugin` (`vite.config.js:8`), Tailwind `3.4` + `tailwindcss-animate`, Radix + shadcn, `cmdk`, `zod`+`react-hook-form`
- **Entrypoints:** `resources/js/app.tsx:1` + `resources/css/app.css:1` → `vite.config.js:9` alias `@` → `resources/js/*` (`tsconfig.json:20`, `vite.config.js:15`)

## Commands (exact, non-obvious)
```bash
composer setup          # install + copy .env.example + key:generate + migrate + npm install + build (composer.json:50)
composer dev            # concurrently: serve + queue:listen + pail + vite (composer.json:58) — needs all 4
composer test           # config:clear + php artisan test (composer.json:62) — NOT phpunit directly
php artisan test --parallel            # what CI runs (ci-cd.yml:104)
php artisan test --filter=InvoiceTest  # single file
php artisan test tests/Feature/SecurityRegressionTest.php
php -l app/Http/Controllers/InvoiceController.php  # verify PHP after edits (required by reviewer prompt)
npm run build           # vite build — only when frontend touched; builds to public/build/ (manifest.json)
npm run typecheck       # tsc --noEmit (tsconfig noUnusedLocals false)
npm run lint            # eslint resources/js --ext .ts,.tsx (package.json:9)
```
> No `npm` in some shells — check `node -v` first. Do not run `npm run build` on every change.

## Architecture
- **Monolith, no API:** `routes/web.php` (247 lines) is the only app router; `routes/webhooks.php:5` empty stub (Stripe/DocuSeal placeholder), `routes/console.php:12` schedules `app:send-deadline-notifications` daily 07:00 — requires `schedule:run` cron.
- **Middleware stack `bootstrap/app.php:16`:** `SecurityHeaders` + `HandleInertiaRequests` + `AddLinkHeadersForPreloadedAssets` globally; aliases `set.tenant`, `requires.two.factor`, `firm.setup`, `redirect.super.admin`, `role`/`permission` (Spatie). Route groups: guest → `firm/setup/{token}` throttle `10,1` → `auth`+`requires.two.factor`+`set.tenant` → `admin` `can:admin-panel` → `superadmin` `role:super_admin` (`routes/web.php:46-247`).
- **Models `app/Models/` (17, all `HasUuids`):** `Firm` generates `nextInvoiceNumber()` `{prefix}-{YYYY}-{0000}` (`Firm.php:65`), `Matter` 16 statuses (`Matter.php:30`), `TimeSession` live timers, `Invoice`/`Payment`/`TrustEntry` append-only. Most use trait `BelongsToFirm`.
- **Docs:** `README.md` is now the project readme (setup, DB bootstrap, CI/deploy). Authoritative spec is `software requirments.md v2.0` (Laravel 11 + PostgreSQL claim) vs `tech req.md v3.0` (Laravel 13) vs `composer.json:12` (`^13.0` wins). Spec says PostgreSQL + RLS; **running app is MySQL** with app-level `BelongsToFirm` scoping — trust `composer.json`/`phpunit.xml`.

## Tenancy & Auth (gotchas that break everything)
- **Tenant isolation:** `app/Models/Concerns/BelongsToFirm.php:21` adds global scope `where firm_id = TenantContext::firmId()` and stamps `firm_id` on `creating`; throws `CrossTenantWriteException` on mismatch. `TenantContext` is set by `SetTenant.php:17` only if `user.firm_id` present and not `super_admin`. Tests bypass CSRF+Inertia checks via `TestCase.php:17`.
- **Access model (3 roles + assignment):** only `super_admin` (platform), `firm_admin` (whole firm), `staff` (assigned matters only) exist; only permissions are `view_finances`/`manage_finances` (granted per user, never by role). `Matter::scopeVisibleTo($user)` + `isAssignedTo()` (`Matter.php`) and `Task::scopeVisibleTo` / `Invoice::scopeVisibleTo` are the scoping primitives — use them instead of hand-rolled firm filters. Closed assigned matters are invisible to staff. Test helpers: `assignToMatter($user, $matter)`, `grantFinances($user, $manage=false)` (`TestCase.php`). Helper `actingAsUser()` must set `session(['totp_verified'=>true])` or `requires.two.factor` redirects to `/two-factor`. Migration `2026_09_16_000001_rebuild_access_model` backfilled `matter_user` from `responsible_user_id` — new matters must attach assignees on create (`MatterController@store` does).
- **Billing/time invariants (reviewer checks):** Money recalculation is server-side in `InvoiceController.php:209` + `TimeController.php:137`; do not trust client line totals. Entries with `is_locked` or `billed=true` cannot be edited/deleted (`TimeController.php:172`). Cancelling/deleting an invoice releases `time_entries`/`expenses` (`InvoiceController.php:362`).

## Frontend Conventions
- **Theme:** Legl teal brand `#01B88E` (`tailwind.config.js:30` `brand.500`). Semantic: `bg-primary` is `#00856E` `170 100% 26%` — the only teal that passes 4.5:1 for white text (`app.css:29`). `--accent #02CA9F` (`app.css:45`) is **decorative only** (chips/dots), never a solid button. `AppLayout.tsx:1` sidebar is hardcoded `#0F172A`.
- **Type scale enforced `app.css:120`:** `text-xs` labels/badges, `text-sm` body/tables, `text-base` values/card titles, `text-xl` KPI — label must never be larger than its value.
- **Fluid root** `html { clamp(14px,12px+0.3125vw,24px) }` (`app.css:148`) — do not use `text-[Npx]` fixed sizes.
- **Paths:** Components under `resources/js/components/` (lowercase) + `ui/` shadcn primitives; pages under `resources/js/Pages/` (PascalCase `.tsx`). `resources/js/components/GlobalSearch.tsx:1` (Cmd+K, 200ms debounce) and `NotificationBell.tsx:1` (poll 45s) are in header.

## Testing & DB
- **One DB everywhere:** `phpunit.xml:26-31` is `mysql` `simplelaw_test` `simplelaw:simplelaw_pass`@`3306`, matching CI (`ci-cd.yml:27-36,85`) and `.env.example:24-29`. `composer test` works out of the box once the two databases + `simplelaw` user exist (see README). No `DB_SSLMODE` — that is PostgreSQL-only and MySQL rejects it. `config/database.php:20` defaults to `mysql`, not `sqlite`, so a missing `DB_CONNECTION` fails loudly.
- **MySQL ENUM ordering:** native `ENUM` sorts by declaration index, not alphabetically. `MatterController::applyTableSort` casts to `CHAR` for the `$direct` columns so status/practice_area/fee match PostgreSQL's A→Z. `TaskController` uses `CASE` for `tasks.status`/`priority` for the same reason. Do **not** blanket-cast in `SortsIndexTables` — its map mixes decimals/datetimes where lexicographic order is wrong (`100` < `20`).
- **Fixtures:** `tests/TestCase.php:83` `createFirmAndAdmin()` / `createFirmAndUser()` use factories (`User::factory()->firmAdmin()->forFirm($firm)`) and auto-assign `firm_admin` role. Always `assignRole()` after factory — role string on model alone is not enough for Spatie gates.
- **Security suite:** `tests/Feature/SecurityRegressionTest.php:13` (SL-01→SL-26) is the real coverage; no `tests/Feature/Security/` directory or Playwright `tests/Browser/` despite spec.

## CI / Deploy
- **Workflow `.github/workflows/ci-cd.yml`:** triggers `push main,v2` + `PR→main`. The `ci` job runs `vendor/bin/pint --test`, `npm ci`, `npm run build`, `cp .env.example .env`, `migrate:fresh --seed`, `php artisan test` against a `mysql:8.0` service, then uploads `public/build` as the `build-assets` artifact. Node is `22` (`ci-cd.yml:15`).
- **Deploy** runs only on `push main` with `needs:ci`: `actions/download-artifact` → `appleboy/scp-action@v1.0.0` pushes assets to `…/public/build` → SSH does `git reset --hard`, `composer install --no-dev`, `artisan down`/`migrate`/cache rebuild/`up`, health check. **The host never runs `npm`** — Node is not needed in production.
- **Not yet in CI:** PHPStan, dependency audit. Horizon restart (`ci-cd.yml` `horizon:terminate`) is a no-op until Phase 2 wires Horizon up.

## Subagents (`opencode.json:4`)
Use without asking: `explore` (read-only, `file_path:line_number`), `backend-specialist` (controllers/models/policies, verify `php -l`), `frontend-specialist` (Pages/Layouts, verify `npm run build`, Legl teal), `reviewer` (check billing server-side, `firm_id` scoping, secrets), `implementer` (execute + verify both).
