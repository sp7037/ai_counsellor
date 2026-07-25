# Book Intent + Location + Visitor Name Hotfix — Rollback Plan

**Application root (production):** `/home2/irmein/ai.srworlds.in`
**Release ID:** book-intent-location-flow-hotfix-20260725
**Commit:** `eec2669f2cf9bfadf4f3d622a041d3acda7a31a8`

## A. Roll back application code only

1. Restore files listed in `FILE_MANIFEST.txt` from the pre-hotfix backup.
2. Restore `public/build/widget.js` and `public/build/manifest.json`.
3. Clear caches (`optimize:clear`).
4. **Do not** roll back migrations — this hotfix adds none.
5. **Do not** modify the production database.
