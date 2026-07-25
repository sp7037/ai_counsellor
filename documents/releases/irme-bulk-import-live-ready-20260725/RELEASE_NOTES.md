# IRME Bulk Import — Live-Ready Release Notes

**Release ID:** irme-bulk-import-live-ready-20260725  
**Branch:** `cursor/irme-bulk-live-readiness-fix`  
**Prior packaged release:** `irme-bulk-import-20260725` (`cursor/irme-bulk-data-import`)  
**Build baseline:** P4F (`4eb1b15`) + bulk import stack + production live-readiness hardening  
**Target environment:** cPanel shared hosting (`ai.srworlds.in`), PHP 8.3, no Terminal

## Summary

This release supersedes **`irme-bulk-import-20260725`** with fixes required before running the IRME CSV bundle against the **existing production tenant** (`IRME001` / site `IRME-MAIN`). The importer still runs only via `php artisan tenant:bulk-import` (cron). There are no new public HTTP import routes.

## Compared to irme-bulk-import-20260725

### CMS ED parent course status

- Parent course **`CMS-ED` / CMS ED** is imported as **active** (canonical counselling course) while child/planned variants remain governed by CSV status and publication guard.
- Conflicting eligibility rows for CMS ED stay **blocked or draft**; they must not auto-publish over live-safe content.

### Knowledge versions and idempotency

- Knowledge items match on stable **UUID** first, then safe fallbacks; ambiguous UUID matches are rejected (recorded as conflicts/errors, no write).
- Re-importing published UUIDs **preserves published state** and avoids creating duplicate version rows when body/title are unchanged.
- Second commit against the same bundle must **not** create a second set of ~96 knowledge rows on production.

### Legacy fee backfill

- `FeeImporter` can **update existing tenant-scoped fee rows** (including legacy CMS ED fee labels) instead of always inserting duplicates.
- Cross-tenant fee rows are never matched or updated.

### Malformed legacy alias detection

- `LegacyMalformedAliasDetector` reports combined pipe-delimited CMS ED aliases as **`legacy_warning`** entries (`legacy_malformed_combined_alias`) in dry-run/commit reports.
- Import **does not** auto-disable malformed aliases; operators use `tenant:disable-malformed-alias` after review.

### Strict tenant and site resolution

- Production import **must** resolve an existing tenant and site (`matched_existing=yes` in console and `report.json` → `resolution`).
- Missing, ambiguous, or cross-tenant site ownership fails fast; **`--ensure-tenant` is blocked outside local/testing**.
- Console summary adds **Conflicts** count separate from generic errors.

### New operator command

- `tenant:disable-malformed-alias` — disables one explicitly confirmed alias (`--tenant`, matching `--confirmation`, plus `--id` or exact `--alias`).

### Tests added in this release

- `tests/Feature/BulkImport/CmsEdParentStatusTest.php`
- `tests/Feature/BulkImport/KnowledgeIdempotencyTest.php`
- `tests/Feature/BulkImport/LegacyFeeBackfillTest.php`
- `tests/Feature/BulkImport/MalformedAliasDetectionTest.php`
- `tests/Feature/BulkImport/TenantSiteResolutionTest.php`
- `tests/Feature/BulkImport/Concerns/BuildsBulkImportBundles.php`
- Updates to `TenantBulkImportCommandTest.php`

## Production parameters

| Parameter | Value |
|-----------|--------|
| Tenant identifier | `IRME001` |
| Site code | `IRME-MAIN` |
| Commit confirmation | `--confirmation=IRME001` |
| Data ZIP (on server) | `storage/app/irme-import/IRME_production_import_bundle.zip` |
| Cron flag prefix | `irme_live_*` (see deployment doc) |

## Deployment

Follow **`CPANEL_BULK_IMPORT_DEPLOYMENT.md`**: backup → extract app ZIP → upload data bundle → migrate cron → dry-run cron → **human review of dry-run report** → commit cron → cache cron → verification → delete crons.

**Do not** create the commit cron until the dry-run `report.json` / `report.csv` pass the production acceptance checklist in the deployment doc.

## Out of scope

- No Composer / `vendor` update in this package.
- No `.env` changes.
- No XLSX on server; CSV bundle only (`IRME_production_import_bundle.zip`).
- No automated deploy.
