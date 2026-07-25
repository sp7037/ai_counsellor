# IRME Bulk Import — Live Matching Hotfix (cPanel, no Terminal)

**Application root:** `/home2/irmein/ai.srworlds.in`  
**Public web root:** `/home2/irmein/ai.srworlds.in/public`  
**PHP:** `/opt/cpanel/ea-php83/root/usr/bin/php`  
**Domain:** `https://ai.srworlds.in`  
**Application package:** `ai-counsellor-irme-bulk-import-live-matching-hotfix-20260725.zip`  
**Application ZIP SHA-256:** `CC216CB0C1F0A98DACA60A5481942C342E524DB499E058FF4B4082601B58E849`  
**Data bundle:** `IRME_production_import_bundle.zip` (unchanged from live-ready release)  
**Data bundle SHA-256:** `3289E951F6B56B4B56F8EBED32DBE3C932CB3B056BA252A0B9CDC9595A758D3B`  
**Tenant CLI arg:** `irme001` · **Site:** `IRME-MAIN`  
**Release folder:** `documents/releases/irme-bulk-import-live-matching-hotfix-20260725/`  
**Baseline commit:** `d5b979d` (live-ready) → **Hotfix:** `43552d9bb52c50df359cee1cec704ff961dd1311`

Do **not** deploy from this document automatically. Do **not** replace `.env`. Do **not** upload `vendor/`, `node_modules/`, secrets, or XLSX. **Never** use `--ensure-tenant` on production.

Verify the application ZIP SHA-256 against `CHECKSUMS.txt` in this release folder after download.

---

## Important: migrations may already be applied

The previous live-ready upload may already have run:

- `2026_07_25_100001_add_bulk_import_support_columns.php`
- `2026_07_25_100002_create_tenant_bulk_import_batches_table.php`

This hotfix adds **no new migrations**. If `storage/app/irme_live_migrate_complete.flag` exists and `migrate:status` shows both Ran, **skip migrate**.

---

## 1. Upload hotfix source

Upload `ai-counsellor-irme-bulk-import-live-matching-hotfix-20260725.zip` via cPanel File Manager and extract **preserving paths** into the application root.

Verify `.env` was not overwritten. Verify `vendor/` was not replaced.

The production CSV bundle does **not** need re-upload if `storage/app/irme-import/IRME_production_import_bundle.zip` is already present and checksum matches `3289E951F6B56B4B56F8EBED32DBE3C932CB3B056BA252A0B9CDC9595A758D3B`.

---

## 2. Clear caches

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_hotfix_cache_clear_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan optimize:clear && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

---

## 3. Delete the old dry-run completion flag

Delete: `storage/app/irme_live_dryrun_complete.flag`

Do **not** delete `irme_live_migrate_complete.flag` if migrations already succeeded.  
Do **not** create a commit cron yet.

---

## 4. Rerun dry-run

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_dryrun_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; BUNDLE=$APP/storage/app/irme-import/IRME_production_import_bundle.zip; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$BUNDLE" --tenant=irme001 --site=IRME-MAIN && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

---

## 5. Review the new report — do not commit unless matched

| Check | Required |
|-------|----------|
| Tenant `matched_existing` | **yes** |
| Site `matched_existing` | **yes** |
| Site `created_from_bundle` | **false** |
| Site `matched_by` | `site_code` **or** `normalized_domain` |
| Tenant site inserts for IRME-MAIN | **0** |
| Institution IRME-DEOBAND | **update/backfill**, not insert |
| CMS ED fees ₹21,500 / ₹70,000 | **2 updates/backfills**, **0 duplicate inserts** |
| Knowledge | ~96 updates/skips, **0 duplicate inserts** |
| Malformed alias | `legacy_malformed_combined_alias` present |
| Errors / unexplained conflicts / deletes | **0** |

**Do not commit** unless the existing site, institution, and CMS ED fees are matched/backfilled.

---

## 6. Commit (only after signed dry-run approval)

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/irme_live_commit_complete.flag; LOG=$APP/storage/logs/irme-bulk-import.log; BUNDLE=$APP/storage/app/irme-import/IRME_production_import_bundle.zip; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan tenant:bulk-import "$BUNDLE" --tenant=irme001 --site=IRME-MAIN --commit --confirmation=irme001 && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

Never add `--ensure-tenant`.

---

## 7. Location availability (Issue 6)

Blank `institution_code` rows in `course_availability.csv` remain **skipped** (planned city-service availability). No fake institutions. Locations stay planned/service-area — not active offices.

---

## 8. Rollback

See `ROLLBACK.md` in this release folder.