# IRME Bulk Import Live-Matching Hotfix — Rollback Plan

**Application root (production):** `/home2/irmein/ai.srworlds.in`  
**Release ID:** irme-bulk-import-live-matching-hotfix-20260725  
**Commit:** `43552d9bb52c50df359cee1cec704ff961dd1311`

## Before rollback

1. Stop and delete any IRME dry-run/commit cron jobs.
2. Capture `storage/logs/irme-bulk-import.log` and latest `storage/app/bulk-imports/*/report.json`.

## A. Roll back application code only

1. Restore files listed in `FILE_MANIFEST.txt` from the pre-hotfix file backup.
2. Clear caches (`optimize:clear`).
3. **Do not** roll back migrations — this hotfix adds none.

## B. Migrations

This hotfix ships **no new migrations**.

## C. Undo a successful commit import

Restore MySQL from the dump taken before commit.

## D. Re-run after rollback

1. Delete `storage/app/irme_live_dryrun_complete.flag` when intentionally re-running dry-run.
2. Follow `CPANEL_BULK_IMPORT_DEPLOYMENT.md`.