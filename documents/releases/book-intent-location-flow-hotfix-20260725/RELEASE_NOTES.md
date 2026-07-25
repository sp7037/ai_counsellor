# Release notes — book-intent-location-flow-hotfix-20260725

**Commit:** `572cda8744d8f4ab0fb9f802915b7aedefba2300`
**Branch:** `cursor/book-intent-location-flow-fix`
**Baseline:** IRME bulk-import live-matching hotfix (`161ba5f` / `43552d9`)

## Fixes

1. **CMS ED book / product queries no longer return course fees**
   - Latest-message book/product intent overrides course-fee intent
   - `StructuredFeeResolver` is skipped for book purchase/price asks
   - Published store-link documents and book FAQs are used instead
   - Verified book prices only; no hallucinated amounts

2. **Required city/location capture is not skipped after name + mobile**
   - Bulk-import `lead_required_fields` maps into progressive qualification
   - Required fields are not skipped by re-ask cooldown during factual interruptions
   - Deterministic replies can show **Use my location** when city is next
   - Cross-site location is not reused for the same mobile number

## Debugger

Search debugger now reports detected intent, explicit/canonical course, structured resolver selection, fee skip reason, store-link/book knowledge results, next missing lead field, location reuse, and lead complete.
