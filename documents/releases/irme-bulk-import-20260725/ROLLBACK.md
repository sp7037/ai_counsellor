# IRME Bulk Import — Rollback Plan

**Application root (production):** `/home2/irmein/ai.srworlds.in`

Use this if the bulk-import release must be reverted or a commit import must be undone.

## Before rollback

1. Stop and **delete all** IRME bulk-import cron jobs immediately.
2. Capture current `storage/logs/irme-bulk-import.log` and latest `storage/app/bulk-imports/*/report.json`.
3. Confirm whether **migrate** and/or **commit** completed (flag files + DB state).

## A. Roll back application code only

If migrations ran but import **commit did not**:

1. Restore application files from the **pre-release file backup** (§3 of deployment doc).
2. Prefer restoring only changed paths listed in `FILE_MANIFEST.txt` if doing surgical rollback.
3. Run cache clear (one-time cron from deployment doc) or restore cached config from backup era.
4. **Do not** roll back migrations unless DB schema incompatibility forces it — new columns are nullable/additive.

## B. Roll back migrations (DBA approval)

Only if the application must be downgraded and columns/tables from this release must be removed:

1. Restore DB from **pre-migration dump** (safest if commit import already ran).
2. Or, on a controlled maintenance window with backup:

```bash
cd /home2/irmein/ai.srworlds.in
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:rollback --step=1 --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:rollback --step=1 --force
```

Order: rollback `2026_07_25_100002_*` first (drops `tenant_bulk_import_batches`), then `2026_07_25_100001_*` (drops added columns). **Data in those columns will be lost.**

Verify with `migrate:status` — both `2026_07_25_*` should show Pending.

## C. Undo a successful commit import

The importer does **not** provide automatic undo.

1. **Recommended:** restore MySQL from the dump taken **before** commit cron (§3 backup).
2. Partial manual undo is error-prone (hundreds of rows across tenants tables) — avoid except for isolated test tenants.

After DB restore, redeploy consistent application code (either pre-import or current) and clear caches.

## D. Re-run import after rollback

1. Delete flag files: `storage/app/irme_bulk_*_complete.flag` (only if intentional re-run).
2. Remove old cron entries; recreate staged crons from `CPANEL_BULK_IMPORT_DEPLOYMENT.md`.
3. Ensure `IRME_production_import_bundle.zip` is present under `storage/app/irme-import/`.

## E. Flag files (prevent accidental re-run)

| Flag | Meaning |
|------|---------|
| `irme_bulk_migrate_complete.flag` | Migrations applied |
| `irme_bulk_dryrun_complete.flag` | Dry-run finished |
| `irme_bulk_commit_complete.flag` | Commit import finished |
| `irme_bulk_cache_clear_complete.flag` | Caches rebuilt |

Delete a flag **only** when deliberately re-executing that step.

## F. Contact / escalation

If migrate fails mid-way, capture log + `migrate:status` output before retrying. If commit fails, DB transaction should roll back — confirm no partial `tenant_bulk_import_batches.committed=1` row before retry.
