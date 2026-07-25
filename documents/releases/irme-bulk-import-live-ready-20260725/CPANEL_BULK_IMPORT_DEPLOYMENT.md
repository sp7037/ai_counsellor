# IRME Bulk Import — cPanel Deployment Plan (no Terminal)

**Application root:** `/home2/irmein/ai.srworlds.in`  
**Public web root:** `/home2/irmein/ai.srworlds.in/public`  
**PHP:** `/opt/cpanel/ea-php83/root/usr/bin/php`  
**Domain:** `https://ai.srworlds.in`  
**Application package:** `ai-counsellor-irme-bulk-import-live-ready-20260725.zip`  
**Application ZIP SHA-256:** `7DE7361506BF2443195371527F42F6A28B912184A78D4677C91E7F368FFE1C39`
**Data bundle:** `IRME_production_import_bundle.zip`  
**Data bundle SHA-256:** `3289E951F6B56B4B56F8EBED32DBE3C932CB3B056BA252A0B9CDC9595A758D3B`  
**Tenant:** `IRME001` · **Site:** `IRME-MAIN`  
**Release folder:** `documents/releases/irme-bulk-import-live-ready-20260725/`  
**Baseline:** P4F (`4eb1b15`) ? **Target:** live-ready bulk import (`cursor/irme-bulk-live-readiness-fix`)

Do **not** deploy from this document automatically. Do **not** replace `.env`. Do **not** upload `vendor/`, `node_modules/`, secrets, or XLSX. Import runs **only** via one-time cPanel cron + `artisan tenant:bulk-import` (no public web routes).

---

## Live production vs empty local tenant

On a **fresh local tenant** (empty database), a dry-run or commit summary may show large **Inserted** counts (for example **0 ? ~96 knowledge items** and many new institutions/courses/fees).

**Production IRME001 already contains live data.** A correct production dry-run should **not** behave like an empty tenant:

- Totals will differ from local “greenfield” runs — expect many **Updated** / **Skipped** rows and fewer **Inserted** rows.
- The acceptance checklist below (section 7) validates **safety**, not parity with a local empty DB.
- Console and `report.json` must show **`matched_existing=yes`** for both tenant and site resolution.

---

## 1. Upload files

Upload from `documents/releases/irme-bulk-import-live-ready-20260725/` via cPanel **File Manager**:

| File | Upload to (suggested) |
|------|------------------------|
| `ai-counsellor-irme-bulk-import-live-ready-20260725.zip` | `/home2/irmein/` or app root temp folder |
| `IRME_production_import_bundle.zip` | **After** creating `storage/app/irme-import/` (see section 2) |

Keep offline copies of `RELEASE_NOTES.md`, `ROLLBACK.md`, and `CHECKSUMS.txt` for operators.

---

## 2. Directories to create

Under `/home2/irmein/ai.srworlds.in/storage/app/`:

1. Create **`irme-import`** (if missing).
2. Upload **`IRME_production_import_bundle.zip`** into `storage/app/irme-import/`.
3. Confirm **`storage/app/bulk-imports/`** exists and is writable (Laravel creates run subfolders automatically).
4. Confirm **`storage/logs/`** is writable (import cron log target).

Do **not** create a second tenant record. Production tenant already exists — the importer matches by `external_code`, slug, uuid, or name.

---

## 3. Backup

Before any file or database change:

1. **Full file backup** of `/home2/irmein/ai.srworlds.in`.
2. **MySQL export** of the production database. Store offline.
3. Record current release baseline and note live widget smoke result.
4. Confirm free disk space for ZIP upload, extract, DB dump, and import reports.
5. Leave **`.env` unchanged** for the entire procedure.

---

## 4. ZIP extract (application package)

1. Upload `ai-counsellor-irme-bulk-import-live-ready-20260725.zip` to a temporary location.
2. Extract **preserving directory paths** so folders merge into the app root: `app/`, `database/`, `tests/`, and `documents/releases/irme-bulk-import-live-ready-20260725/`.
3. Verify **`.env` was not overwritten**.
4. Verify **`vendor/` was not replaced** (this package does not include Composer dependencies).
5. Verify **`storage/`** user content and logs were not wiped.
6. Verify package integrity using `CHECKSUMS.txt` (SHA-256) before extract.

---

## 5. Migrations

This release adds **two** migrations (see `MIGRATION_MANIFEST.txt`):

- `2026_07_25_100001_add_bulk_import_support_columns.php`
- `2026_07_25_100002_create_tenant_bulk_import_batches_table.php`

Run migrations **once** via one-time cron (section 6) **before** dry-run/commit import.

**Migrate cron (single line, once per minute until flag exists):**

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_migrate_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan migrate --force && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Confirm `storage/app/irme_live_migrate_complete.flag` exists and log shows no errors. Then **remove this cron** (section 14).

---

## 6. Cron commands (overview)

Use **one command per cron job**, each **once per minute**, with a **flag file** so the job runs only once.

| Step | Flag file | Purpose |
|------|-----------|---------|
| Migrate | `storage/app/irme_live_migrate_complete.flag` | `artisan migrate --force` |
| Dry-run import | `storage/app/irme_live_dryrun_complete.flag` | Validate CSV bundle, no DB writes |
| Commit import | `storage/app/irme_live_commit_complete.flag` | Transactional import (**after human review**) |
| Cache rebuild | `storage/app/irme_live_cache_clear_complete.flag` | `optimize:clear` + caches |

Shared log: **`storage/logs/irme-bulk-import.log`**

**Never** use `--ensure-tenant` on production (`APP_ENV` must not be `local` / `testing`).

**Do not** create the **commit** cron until the dry-run report is downloaded, reviewed, and signed off (section 7–9).

Commit requires **`--commit --confirmation=IRME001`** only after dry-run approval.

---

## 7. Production dry-run acceptance checklist

After dry-run cron completes, download the latest **`report.json`** from **`storage/app/bulk-imports/<timestamp>_<uuid>/`**.

Confirm **all** of the following before any commit cron is created:

| Check | Expected |
|-------|----------|
| Deletes | **Zero** delete actions in report (importer is upsert/skip only) |
| New tenants | **Zero** new tenant rows — `resolution.tenant.matched_existing_tenant` is true; tenant count unchanged |
| Cross-tenant records | **Zero** cross-tenant matches/updates (fee/knowledge/site ownership stays within IRME001) |
| Unresolved sites | **Zero** unresolved site errors — `resolution.site.matched_existing_site` is true for `IRME-MAIN` |
| Errors | **`errors`: 0** and **`conflicts`: 0** in summary |
| Knowledge duplicates | **No duplicate ~96 knowledge records** — second dry-run would show skips/updates, not doubled inserts |
| CMS ED fees | **No duplicate CMS ED fee rows** for the same canonical labels; legacy fees backfill as updates where expected |
| CMS ED course | **One canonical CMS ED course (`CMS-ED`) active** |
| CMS ED fee variants | **Both published CMS ED fee variants** present (direct programme + university partner labels) |
| Conflicting eligibility | Conflicting CMS ED eligibility remains **blocked/draft**, not forced published |
| Publication blocks | **~30 `blocked_publish` rows** (or equivalent explained in report reasons) |
| Malformed legacy alias | At least one **`legacy_warning`** with reason **`legacy_malformed_combined_alias`** identified (report only — not auto-disabled) |
| Planned courses | Planned/future courses remain **inactive** per CSV/guard |
| Planned locations | Planned locations are **not** described or promoted as active offices in published knowledge |

Also confirm console/log lines include **`matched_existing=yes`** for tenant and site.

If any check fails, fix data or code **before** commit. **Do not** add the commit cron.

---

## 8. Dry-run cron

After migrations succeed and `IRME_production_import_bundle.zip` is in `storage/app/irme-import/`:

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_dryrun_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$APP/storage/app/irme-import/IRME_production_import_bundle.zip" --tenant=IRME001 --site=IRME-MAIN --dry-run && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Dry-run performs **no** database writes.

---

## 9. Report location and File Manager inspect

Reports are written under:

**`storage/app/bulk-imports/<timestamp>_<uuid>/`**

Files:

- **`report.json`** — summary counts and per-row audit entries.
- **`report.csv`** — spreadsheet-friendly audit export.

Steps:

1. Open the latest folder under `storage/app/bulk-imports/`.
2. Download **`report.json`**; confirm `"dry_run": true`.
3. Walk section **7** checklist.
4. Confirm **`storage/app/irme_live_dryrun_complete.flag`** exists.
5. Confirm log ends without PHP fatals.

**Only after operator sign-off** proceed to section 10 (commit cron).

---

## 10. Commit cron

**Create this cron only after dry-run approval.** This writes to the database transactionally.

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_commit_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$APP/storage/app/irme-import/IRME_production_import_bundle.zip" --tenant=IRME001 --site=IRME-MAIN --commit --confirmation=IRME001 && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Requirements:

- `--confirmation=IRME001` must **exactly** match `--tenant=IRME001`.
- Do **not** pass `--ensure-tenant`.
- Remove dry-run cron before or after commit (do not leave both enabled).

Inspect commit **`report.json`**: `"dry_run": false`, `errors: 0`, expected insert/update counts.

Optional post-commit alias cleanup (manual, separate maintenance window):

```text
/opt/cpanel/ea-php83/root/usr/bin/php artisan tenant:disable-malformed-alias --tenant=IRME001 --site=IRME-MAIN --id=<alias_id> --confirmation=IRME001
```

---

## 11. Cache clear

After successful commit:

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_cache_clear_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan optimize:clear && "$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Remove this cron after the flag file appears (section 14).

---

## 12. Verification

1. **Site health:** `https://ai.srworlds.in` loads; tenant admin login works.
2. **Migrations:** Both `2026_07_25_*` migrations show **Ran**.
3. **Import batch:** `tenant_bulk_import_batches` contains `committed = 1` for IRME001 (phpMyAdmin, read-only).
4. **Knowledge smoke:** Widget/admin answers CMS ED fee/eligibility using imported data.
5. **Logs:** `storage/logs/irme-bulk-import.log` shows dry-run then commit completion.
6. **Flags:** `storage/app/irme_live_*_complete.flag` files present only if steps succeeded.

Optional read-only verify cron (run once, then delete):

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; LOG=$APP/storage/logs/irme-bulk-import.log; cd "$APP" && { echo "=== IRME LIVE BULK VERIFY $(date -u) ==="; "$PHP" artisan migrate:status | grep 2026_07_25 || true; } >> "$LOG" 2>&1'
```

---

## 13. Cron lifetime

- Each one-time job runs **once per minute** only while that step is active.
- Each job self-disables after creating its flag file (shell must succeed end-to-end).
- Typical wall time: migrate ? dry-run ? **human review** ? commit ? cache.
- Do **not** chain migrate + dry-run + commit in one cron line.

---

## 14. Delete crons

After **each** step succeeds:

1. Delete that cron entry in cPanel **Cron Jobs**.
2. When all steps complete, ensure **no** IRME live-import crons remain.
3. Leave the standard Laravel **`schedule:run`** cron unchanged.

---

## 15. Rollback

See **`ROLLBACK.md`** in this release folder.

---

## 16. Cleanup CSV / bundle on server

After successful commit and verification:

1. Download final reports from `storage/app/bulk-imports/` for records.
2. Delete or offline-archive **`storage/app/irme-import/IRME_production_import_bundle.zip`**.
3. Retain `storage/app/bulk-imports/` audit folders per policy.
4. Remove temporary upload ZIPs from `/home2/irmein/`.

---

## 17. Security

- **No public routes** for bulk import; CLI/cron only.
- **Do not** use `--ensure-tenant` on production.
- **Confirmation gate:** commit requires `--confirmation=IRME001`.
- **Tenant matching only** — never create duplicate IRME tenant; bundle excludes `tenant_config.csv` intentionally.
- Protect **`storage/app/irme-import/`** and **`storage/app/bulk-imports/`** from web access.
- Verify ZIP SHA-256 against **`CHECKSUMS.txt`** before extract.

---

## Operator sequence (quick reference)

1. Backup (section 3)  
2. Extract application ZIP (section 4)  
3. Upload data bundle to `storage/app/irme-import/` (sections 1–2)  
4. Cron: migrate (section 5) ? remove cron  
5. Cron: dry-run (section 8) ? inspect reports (sections 7–9) ? **stop — no commit cron yet**  
6. After checklist sign-off: cron commit (section 10) ? inspect reports ? remove cron  
7. Cron: cache clear (section 11) ? remove cron  
8. Verification (section 12)  
9. Cleanup (section 16)  
10. All crons deleted (section 14)
