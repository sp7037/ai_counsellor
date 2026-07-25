# IRME Bulk Import — Release Notes

**Release ID:** irme-bulk-import-20260725  
**Branch:** `cursor/irme-bulk-data-import`  
**Build baseline:** P4F (`4eb1b15`) + uncommitted bulk-import work packaged for production  
**Target environment:** cPanel shared hosting (`ai.srworlds.in`), PHP 8.3, no Terminal

## Summary

This release adds a **tenant-scoped CSV/ZIP bulk import** pipeline for IRME master data (sites, institutions, courses, fees, eligibility, documents, knowledge items, widget configuration) and wires imported structures into **knowledge retrieval** (aliases, structured fees, query understanding, conversation context).

Imports run **only** via `php artisan tenant:bulk-import` (cron on production). There are **no** new public HTTP endpoints for import.

## Why

- Load IRME counselling catalogue and knowledge from curated CSVs without manual admin entry.
- Preserve **publication guardrails** (blocked publish counts surfaced in reports).
- Match the **existing production tenant** (`IRME001` / site `IRME-MAIN`) without creating duplicates.
- Support **dry-run → review → commit** with auditable reports under `storage/app/bulk-imports/`.

## What changed

### New

- `tenant:bulk-import` Artisan command with `--dry-run`, `--commit`, `--confirmation`, and local-only `--ensure-tenant`.
- `App\Services\BulkImport\*` orchestrator, schema validation, entity importers, bundle reader, audit reporting.
- Migrations for import support columns and `tenant_bulk_import_batches` audit table.
- `StructuredFeeResolver` and tests for course/fee resolution from imported data.
- Production CSV bundle (`IRME_production_import_bundle.zip`) — importable sheets only; **no** `tenant_config.csv`.

### Updated

- Models: `Tenant`, `Course`, `KnowledgeAlias`, `KnowledgeFee`; enum `KnowledgeFeeType`.
- Knowledge services: alias resolution, evidence composition, query understanding, dry-run search, published search, conversation knowledge context.
- `ConversationService` — uses enriched knowledge context for widget answers.
- `PublicationGuard` — import-safe publish checks.

### Tests shipped in package

- `tests/Feature/BulkImport/TenantBulkImportCommandTest.php`
- `tests/Feature/Knowledge/StructuredFeeCourseResolutionTest.php`

## Production parameters

| Parameter | Value |
|-----------|--------|
| Tenant identifier | `IRME001` |
| Site code | `IRME-MAIN` |
| Commit confirmation | `--confirmation=IRME001` |
| Data ZIP path (on server) | `storage/app/irme-import/IRME_production_import_bundle.zip` |

## Deployment

Follow **`CPANEL_BULK_IMPORT_DEPLOYMENT.md`**: backup → extract app ZIP → upload data bundle → migrate cron → dry-run cron → review reports → commit cron → cache cron → verification → delete crons → optional bundle cleanup.

## Out of scope

- No Composer/`vendor` update in this package (unchanged from P4F assumption).
- No `.env` changes.
- No XLSX on server; CSV bundle only.
- No automated deploy — operator-driven cPanel steps only.
