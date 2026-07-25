# IRME Bulk Import — Live Matching Hotfix (2026-07-25)

**Branch:** `cursor/irme-bulk-live-matching-hotfix`  
**Commit:** `43552d9bb52c50df359cee1cec704ff961dd1311`  
**Parent live-ready:** `d5b979d5f6affab30882126ec231ce078ef61d82`

## Why

First production dry-run matched the IRME tenant but wrongly proposed a new site, a new Deoband institution, CMS ED fee inserts, and missed the malformed combined alias on the live site.

## Fixes

1. Site: exact site_code, then unique same-tenant normalized domain; backfill blank site_code.
2. Institution: exact code, then unique name+city(+state); backfill code; material-conflict protection.
3. Fees: legacy match on dry-run even when course id is virtual; preserve IDs.
4. Aliases: detect malformed combined aliases on the matched existing site; never auto-disable.
5. Locations: Outcome A — blank institution_code availability rows stay skipped.

## Migrations

None.

## Tests

Focused matching suites + broader BulkImport/KnowledgeImport: **61 passed**.