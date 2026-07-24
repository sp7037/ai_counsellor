# P4F — cPanel Deployment Plan (no Terminal)

**Application root:** `/home2/irmein/ai.srworlds.in`  
**PHP:** `/opt/cpanel/ea-php83/root/usr/bin/php`  
**Domain:** `https://ai.srworlds.in`  
**Package:** `ai-counsellor-p4-intelligence-leads-knowledge-production-20260724.zip`  
**ZIP SHA-256:** `183a59bc68bbbf8985048ab810a54a1108e3220624729e319d62f7fe5f39c2be`  
**Baseline:** `314624b` (P3) → **Target:** `d4af839` (P4E)

Do **not** replace `.env`. Do **not** upload secrets. Do **not** leave temporary cron jobs enabled.

---

## A. Before upload

1. Download a **complete file backup** of `/home2/irmein/ai.srworlds.in` (cPanel Backup / File Manager archive).
2. **Export the production database** (phpMyAdmin / cPanel MySQL dump). Store offline.
3. Record the current deployed release note / known commit (`314624b` P3 widget-window).
4. Confirm **disk space** for ZIP + extract + DB dump.
5. Keep the existing **`.env` unchanged** throughout.
6. Confirm the live site loads (login page / widget) **before** changes.

---

## B. Upload and extraction

1. Upload the ZIP to a temporary location (e.g. `/home2/irmein/` or inside the app root). Prefer extracting so paths land directly under the application root.
2. Extract **preserving paths**. After extract, these top-level folders must merge into the app root: `app/`, `config/`, `database/`, `resources/`, `routes/`.
3. Confirm **`.env` was not replaced**.
4. Confirm **`storage/` user uploads / logs** were not wiped (this package does not include `storage/`).
5. Confirm **`vendor/` was not replaced** — this release does **not** include vendor (`composer.json` / `composer.lock` unchanged vs P3).

---

## C. Maintenance-mode decision

Migrations are **additive** plus a `widget_sessions.expires_at` schema correction (no table drops of live business data).

**Recommended approach (short maintenance window):**

1. Backup (already done)
2. Upload + extract files
3. `artisan down` (short)
4. `artisan migrate --force`
5. `artisan optimize:clear` then safe caches
6. Verification
7. `artisan up`
8. Remove cron entries

Reasoning: migrate is fast; avoiding mid-request schema races is worth a brief downtime.

---

## D. One-time protected release cron (full)

Create a **once-per-minute** cron, then **delete it immediately** after success.

Paste as a **single line** in cPanel Cron:

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/p4f_release_complete.flag; LOG=$APP/storage/logs/p4f-release.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan down --retry=60 && "$PHP" artisan migrate --force && "$PHP" artisan optimize:clear && "$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache && "$PHP" artisan event:cache && "$PHP" artisan up && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Notes (locally verified on PHP 8.3.31):

- `route:cache` is **safe** (no Closure routes).
- `config:cache`, `view:cache`, `event:cache` succeeded locally.
- `queue:restart` omitted (shared hosting / no dedicated queue worker assumed).
- Flag is created **only if** the whole chain succeeds (including `up`).

If migrate fails, the app may remain in maintenance until you run `artisan up` (see rollback doc).

---

## E. Migration-only cron (safer staged)

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/p4f_migrate_complete.flag; LOG=$APP/storage/logs/p4f-release.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan migrate --force && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

---

## F. Cache-only cron (after migration succeeds)

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/p4f_cache_complete.flag; LOG=$APP/storage/logs/p4f-release.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan optimize:clear && "$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache && "$PHP" artisan event:cache && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

---

## G. Verification cron (read-only)

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; LOG=$APP/storage/logs/p4f-verify.log; cd "$APP" && { echo "=== P4F VERIFY $(date -u) ==="; "$PHP" -v | head -1; "$PHP" artisan --version; "$PHP" artisan env; "$PHP" artisan migrate:status | grep 2026_07_24 || true; "$PHP" artisan tinker --execute="echo \"aliases=\".(Schema::hasTable(\"knowledge_aliases\")?\"yes\":\"no\").PHP_EOL; echo \"conv_meta=\".(Schema::hasColumn(\"conversations\",\"metadata\")?\"yes\":\"no\").PHP_EOL; echo \"settings_meta=\".(Schema::hasColumn(\"tenant_settings\",\"metadata\")?\"yes\":\"no\").PHP_EOL; echo \"sites_meta=\".(Schema::hasColumn(\"tenant_sites\",\"metadata\")?\"yes\":\"no\").PHP_EOL; \$r=DB::selectOne(\"SHOW COLUMNS FROM widget_sessions LIKE \\\"expires_at\\\"\"); echo \"expires_extra=\".(\$r->Extra??\"\").PHP_EOL;"; } >> "$LOG" 2>&1'
```

Do **not** dump `.env` or secrets. Remove this cron after one successful run.

Expected:

- Four `2026_07_24_*` migrations **Ran**
- `aliases=yes`, `conv_meta=yes`, `settings_meta=yes`, `sites_meta=yes`
- `expires_extra=` empty (no `on update`)

---

## H. Remove cron

After `storage/logs/p4f-release.log` shows success and the flag file exists:

1. Delete **every** temporary P4F cron entry immediately.
2. Keep the permanent `schedule:run` cron unchanged.

---

## I. Operator checklist after cron

1. Visit `https://ai.srworlds.in` — no 500s.
2. Incognito widget smoke (see `P4F_POST_DEPLOYMENT_QA.md`).
3. Complete `P4F_IRME_CONFIGURATION_CHECKLIST.md` in tenant admin.
4. Remove flag files later if desired (`storage/app/p4f_*.flag`) — optional; they only prevent re-run.
