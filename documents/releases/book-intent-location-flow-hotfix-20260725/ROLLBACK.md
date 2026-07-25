# Book Intent + Location Capture Hotfix — Rollback Plan

**Application root (production):** `/home2/irmein/ai.srworlds.in`
**Release ID:** book-intent-location-flow-hotfix-20260725
**Commit:** `572cda8744d8f4ab0fb9f802915b7aedefba2300`

## Before rollback

1. Note any widget behaviour changes observed after deploy.
2. Keep a copy of the uploaded ZIP and `CHECKSUMS.txt`.

## A. Roll back application code only

1. Restore files listed in `FILE_MANIFEST.txt` (runtime MODIFY/ADD paths) from the pre-hotfix file backup.
2. Restore `public/build/widget.js` and `public/build/manifest.json` from the backup.
3. Clear caches (`optimize:clear`).
4. **Do not** roll back migrations — this hotfix adds none.
5. **Do not** modify the production database during rollback.

## B. Migrations

This hotfix ships **no new migrations**.
