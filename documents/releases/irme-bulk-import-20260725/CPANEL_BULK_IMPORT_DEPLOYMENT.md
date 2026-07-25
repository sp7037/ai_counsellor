# IRME Bulk Import — cPanel Deployment Plan (no Terminal)

**Application root:** `/home2/irmein/ai.srworlds.in`  
**Public web root:** `/home2/irmein/ai.srworlds.in/public`  
**PHP:** `/opt/cpanel/ea-php83/root/usr/bin/php`  
**Domain:** `https://ai.srworlds.in`  
**Application package:** `ai-counsellor-irme-bulk-import-20260725.zip`  
**Application ZIP SHA-256:** `b4a11e80d6b5b3f472a84cfbe0bfa4cc9f238062188c62fb2f3ed829bd721a5b`  
**Data bundle:** `IRME_production_import_bundle.zip`  
**Data bundle SHA-256:** `fe8f401129901c728391124805504e24fd8c554dde9b18952096f33a904142b8`  
**Tenant:** `IRME001` · **Site:** `IRME-MAIN`  
**Baseline:** P4F (`4eb1b15`) → **Target:** IRME bulk import (branch `cursor/irme-bulk-data-import`)

Do **not** deploy from this document automatically. Do **not** replace `.env`. Do **not** upload `vendor/`, `node_modules/`, secrets, or XLSX. Import runs **only** via one-time cPanel cron + `artisan tenant:bulk-import` (no public web routes).

---
## 1. Upload files

Upload these from `documents/releases/irme-bulk-import-20260725/` to the server (cPanel **File Manager**):

| File | Upload to (suggested) |
|------|------------------------|
| `ai-counsellor-irme-bulk-import-20260725.zip` | `/home2/irmein/` or app root temp folder |
| `IRME_production_import_bundle.zip` | **After** creating `storage/app/irme-import/` (see §2) |

Keep offline copies of `RELEASE_NOTES.md`, `ROLLBACK.md`, and `CHECKSUMS.txt` for operators.

---

## 2. Directories to create

In File Manager under `/home2/irmein/ai.srworlds.in/storage/app/`:

1. Create folder **`irme-import`** (if missing).
2. Upload **`IRME_production_import_bundle.zip`** into `storage/app/irme-import/`.
3. Confirm **`storage/app/bulk-imports/`** exists and is writable (Laravel creates run subfolders automatically).
4. Confirm **`storage/logs/`** is writable (import cron log target).

Do **not** create a second tenant record. Production tenant already exists — the importer matches by `external_code`, slug, uuid, or name.

---

## 3. Backup

Before any file or database change:

1. **Full file backup** of `/home2/irmein/ai.srworlds.in` (cPanel Backup or File Manager archive).
2. **MySQL export** of the production database (phpMyAdmin / cPanel dump). Store offline.
3. Record current release baseline (P4F / commit `4eb1b15`) and note live widget smoke result.
4. Confirm free disk space for ZIP upload, extract, DB dump, and import reports.
5. Leave **`.env` unchanged** for the entire procedure.

---

## 4. ZIP extract (application package)

1. Upload `ai-counsellor-irme-bulk-import-20260725.zip` to a temporary location.
2. Extract **preserving directory paths** so folders merge into the app root: `app/`, `database/`, `tests/`, and `documents/releases/irme-bulk-import-20260725/`.
3. Verify **`.env` was not overwritten**.
4. Verify **`vendor/` was not replaced** (this package does not include Composer dependencies).
5. Verify **`storage/`** user content and logs were not wiped.
6. Optionally verify package integrity using `CHECKSUMS.txt` (SHA-256) before extract.

---

## 5. Migrations

This release adds **two** migrations (see `MIGRATION_MANIFEST.txt`):

- `2026_07_25_100001_add_bulk_import_support_columns.php` — additive columns / indexes for import keys and fee metadata.
- `2026_07_25_100002_create_tenant_bulk_import_batches_table.php` — audit table for import batches.

Run migrations **once** via one-time cron (§6) **before** dry-run/commit import. Migrations are additive; no business tables are dropped.

**Migrate cron (single line, once per minute until flag exists):**

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_bulk_migrate_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan migrate --force && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

In File Manager, confirm `storage/app/irme_bulk_migrate_complete.flag` exists and log shows no errors. Then **remove this cron** (§14).

---

## 6. Cron commands (overview)

Because cPanel **Terminal is not available**, use **one command per cron job**, each **once per minute**, with a **flag file** so the job runs only once.

| Step | Flag file | Purpose |
|------|-----------|---------|
| Migrate | `storage/app/irme_bulk_migrate_complete.flag` | `artisan migrate --force` |
| Dry-run import | `storage/app/irme_bulk_dryrun_complete.flag` | Validate CSV bundle, no DB writes |
| Commit import | `storage/app/irme_bulk_commit_complete.flag` | Transactional import |
| Cache rebuild | `storage/app/irme_bulk_cache_clear_complete.flag` | `optimize:clear` + caches |

Shared log: **`storage/logs/irme-bulk-import.log`**

**Never** use `--ensure-tenant` on production. Use **`--commit --confirmation=IRME001`** only after dry-run approval.

---

## 7. Dry-run

After migrations succeed and `IRME_production_import_bundle.zip` is in `storage/app/irme-import/`:

**Dry-run cron (single line):**

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_bulk_dryrun_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$APP/storage/app/irme-import/IRME_production_import_bundle.zip" --tenant=IRME001 --site=IRME-MAIN --dry-run && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Expected: console summary in log with **Errors: 0** (or fix CSV/package before commit). Dry-run performs **no** database writes.

---

## 8. Report location

Each import run writes artifacts under:

**`storage/app/bulk-imports/<timestamp>_<uuid>/`**

Files:

- **`report.json`** — summary counts (`inserted`, `updated`, `skipped`, `errors`, `blocked_publish`) and per-row audit entries.
- **`report.csv`** — same data in CSV form for spreadsheet review.

Dry-run and commit each create their own subdirectory. Download via File Manager for offline review. Do not expose `storage/` via public URL.

---

## 9. File Manager inspect (after dry-run)

1. Open latest folder under `storage/app/bulk-imports/`.
2. Download **`report.json`** and confirm `"dry_run": true`.
3. Confirm **`errors`** is `0` (or resolve all error rows before commit).
4. Review **`blocked_publish`** rows — publication guard may block unsafe publishes until data is corrected.
5. Spot-check `sites.csv` / `IRME-MAIN` and institution keys in the report.
6. Confirm log **`storage/logs/irme-bulk-import.log`** ends without PHP fatal errors.
7. Confirm flag **`storage/app/irme_bulk_dryrun_complete.flag`** exists.

Only proceed to commit when operators sign off on the dry-run report.

---

## 10. Commit cron

After dry-run approval, add the commit cron (**single line**). This writes to the database transactionally.

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_bulk_commit_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$APP/storage/app/irme-import/IRME_production_import_bundle.zip" --tenant=IRME001 --site=IRME-MAIN --commit --confirmation=IRME001 && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Requirements:

- `--confirmation=IRME001` must **exactly** match `--tenant=IRME001`.
- Do **not** pass `--ensure-tenant`.
- Remove dry-run cron before or after commit (do not leave both enabled).

Inspect commit **`report.json`**: `"dry_run": false`, `errors: 0`, and expected insert/update counts.

---

## 11. Cache clear

After successful commit migration/import:

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_bulk_cache_clear_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan optimize:clear && "$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Remove this cron after the flag file appears (§14).

---

## 12. Verification

Manual checks (no new permanent crons required):

1. **Site health:** `https://ai.srworlds.in` loads without 500 errors; tenant admin login works.
2. **Migration status:** In a future read-only cron or local clone, `php artisan migrate:status` shows both `2026_07_25_*` migrations **Ran**.
3. **Import batch row:** Table `tenant_bulk_import_batches` contains a row with `committed = 1` for tenant IRME001 (phpMyAdmin — read only).
4. **Knowledge smoke:** Widget or admin knowledge search returns IRME course/fee answers for a known alias (see `RELEASE_NOTES.md`).
5. **Logs:** `storage/logs/irme-bulk-import.log` shows dry-run then commit completion.
6. **Flags:** All `storage/app/irme_bulk_*_complete.flag` files present only if steps succeeded.

Optional read-only verify cron (run once, then delete):

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; LOG=$APP/storage/logs/irme-bulk-import.log; cd "$APP" && { echo "=== IRME BULK VERIFY $(date -u) ==="; "$PHP" artisan migrate:status | grep 2026_07_25 || true; "$PHP" artisan tinker --execute="echo \"batches=\".(Schema::hasTable(\"tenant_bulk_import_batches\")?\"yes\":\"no\").PHP_EOL;"; } >> "$LOG" 2>&1'
```

---

## 13. Cron lifetime

- Set each one-time job to run **once per minute** only while that step is active.
- Each job self-disables after creating its **flag file** (same shell invocation must succeed end-to-end).
- Typical wall time: migrate (minutes), dry-run (minutes), operator review (human), commit (minutes), cache (minutes).
- Do **not** stack migrate + dry-run + commit in one cron line unless you fully understand failure modes; staged flags are safer.

---

## 14. Delete crons

After **each** step succeeds (flag file + log OK):

1. Delete that cron entry immediately in cPanel **Cron Jobs**.
2. When all steps complete, ensure **no** IRME bulk-import crons remain (migrate, dry-run, commit, cache, verify).
3. Leave the standard Laravel **`schedule:run`** cron unchanged.

Optional: delete flag files later if you need to re-run a step deliberately (see `ROLLBACK.md`).

---

## 15. Rollback

See **`ROLLBACK.md`** in this release folder for code restore, migration rollback order, and import data considerations.

Summary:

- Restore pre-release files from backup if application code must revert.
- Roll back migrations only with DBA approval (`migrate:rollback` for the two `2026_07_25_*` steps) — understand column data loss.
- Import commit is **not** auto-reversed; restore DB from pre-import dump if commit must be undone.

---

## 16. Cleanup CSV / bundle on server

After successful commit and verification:

1. Download final **`report.json` / `report.csv`** from `storage/app/bulk-imports/` for records.
2. Delete **`storage/app/irme-import/IRME_production_import_bundle.zip`** from production (or move offline) to reduce exposure of bulk configuration data.
3. Keep **`storage/app/bulk-imports/`** audit folders per retention policy, or archive offline and prune old runs.
4. Remove temporary upload ZIPs from `/home2/irmein/` if copied there.
5. Do not commit production CSVs back into git.

---

## 17. Security

- **No public routes** for bulk import; CLI/cron only.
- **Do not** use `--ensure-tenant` on production (`APP_ENV` must not be `local`).
- **Confirmation gate:** commit requires `--confirmation=IRME001`.
- **Tenant matching only** — never create duplicate IRME tenant; bundle excludes `tenant_config.csv` intentionally.
- Protect **`storage/app/irme-import/`** and **`storage/app/bulk-imports/`** from web access (default Laravel layout).
- Do not paste `.env`, API keys, or DB passwords into cron commands or tickets.
- Restrict File Manager / cPanel access during the maintenance window.
- Verify ZIP SHA-256 against **`CHECKSUMS.txt`** before extract.

---

## Operator sequence (quick reference)

1. Backup (§3)  
2. Extract application ZIP (§4)  
3. Upload data bundle to `storage/app/irme-import/` (§1–2)  
4. Cron: migrate (§5) → remove cron  
5. Cron: dry-run (§7) → inspect reports (§8–9) → remove cron  
6. Cron: commit (§10) → inspect reports → remove cron  
7. Cron: cache clear (§11) → remove cron  
8. Verification (§12)  
9. Cleanup (§16)  
10. All crons deleted (§14)


