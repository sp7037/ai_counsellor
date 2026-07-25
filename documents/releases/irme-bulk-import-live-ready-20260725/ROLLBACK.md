# IRME Bulk Import Live-Ready — Rollback Plan

**Application root (production):** `/home2/irmein/ai.srworlds.in`  
**Release ID:** irme-bulk-import-live-ready-20260725

Use this if the live-ready bulk-import release must be reverted or a commit import must be undone.

## Before rollback

1. Stop and **delete all** IRME live-import cron jobs immediately.
2. Capture `storage/logs/irme-bulk-import.log` and the latest `storage/app/bulk-imports/*/report.json`.
3. Confirm whether **migrate** and/or **commit** completed (`irme_live_*` flag files + DB state).

## A. Roll back application code only

If migrations ran but import **commit did not**:

1. Restore application files from the **pre-release file backup** (section 3 of deployment doc).
2. Prefer restoring only paths listed in `FILE_MANIFEST.txt` for surgical rollback.
3. Run cache clear (one-time cron from deployment doc) or restore cached config from backup era.
4. **Do not** roll back migrations unless schema incompatibility forces it — new columns are additive/nullable.

## B. Roll back migrations (DBA approval)

Only if the application must be downgraded and this release’s schema must be removed:

```bash
cd /home2/irmein/ai.srworlds.in
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:rollback --step=1 --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:rollback --step=1 --force
```

Order: rollback `2026_07_25_100002_*` first (drops `tenant_bulk_import_batches`), then `2026_07_25_100001_*`. **Data in added columns will be lost.**

Verify with `migrate:status` — both `2026_07_25_*` migrations should show Pending.

## C. Undo a successful commit import

The importer does **not** provide automatic undo.

1. **Recommended:** restore MySQL from the dump taken **before** commit cron.
2. Partial manual undo across tenants/knowledge/fees is error-prone — avoid except on disposable test tenants.

After DB restore, redeploy consistent application code and clear caches.

## D. Re-run import after rollback

1. Delete flag files: `storage/app/irme_live_*_complete.flag` only when intentionally re-running that step.
2. Remove old cron entries; recreate staged crons from `CPANEL_BULK_IMPORT_DEPLOYMENT.md`.
3. Ensure `IRME_production_import_bundle.zip` is present under `storage/app/irme-import/`.

## E. Flag files (prevent accidental re-run)

| Flag | Meaning |
|------|---------|
| `irme_live_migrate_complete.flag` | Migrations applied |
| `irme_live_dryrun_complete.flag` | Dry-run finished |
| `irme_live_commit_complete.flag` | Commit import finished |
| `irme_live_cache_clear_complete.flag` | Caches rebuilt |

Delete a flag **only** when deliberately re-executing that step.

## F. Malformed alias cleanup

If `tenant:disable-malformed-alias` was run post-import, record which alias IDs were disabled before DB restore. Re-disabling after a partial rollback is a separate manual step.

## G. Escalation

If migrate fails mid-way, capture log + `migrate:status` before retrying. If commit fails, the DB transaction should roll back — confirm no partial `tenant_bulk_import_batches.committed=1` row before retry.
