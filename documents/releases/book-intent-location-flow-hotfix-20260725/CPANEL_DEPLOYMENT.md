# Book Intent + Location Capture Hotfix (cPanel, no Terminal)

**Application root:** `/home2/irmein/ai.srworlds.in`
**Public web root:** `/home2/irmein/ai.srworlds.in/public`
**PHP:** `/opt/cpanel/ea-php83/root/usr/bin/php`
**Domain:** `https://ai.srworlds.in`
**Application package:** `ai-counsellor-book-intent-location-flow-hotfix-20260725.zip`
**Application ZIP SHA-256:** `7ED3BFD354A35352C33FB43FB3DE582D898BCB2448234E18244F57C42927315C`
**Release folder:** `documents/releases/book-intent-location-flow-hotfix-20260725/`
**Commit:** `572cda8744d8f4ab0fb9f802915b7aedefba2300`

Do **not** deploy from this document automatically. Do **not** replace `.env`. Do **not** upload `vendor/`, `node_modules/`, secrets, SQL dumps, or XLSX. **Do not** run bulk import for this hotfix. **Do not** modify the production database.

Verify the application ZIP SHA-256 against `CHECKSUMS.txt` in this release folder after download.

---

## Important

This hotfix adds **no new migrations**. Skip `migrate`.

---

## 1. Backup current files

Before extract, download/copy the current versions of every path in `FILE_MANIFEST.txt` (especially `public/build/widget.js`).

---

## 2. Upload hotfix source

Upload `ai-counsellor-book-intent-location-flow-hotfix-20260725.zip` via cPanel File Manager and extract **preserving paths** into the application root.

Verify `.env` was not overwritten. Verify `vendor/` was not replaced.

---

## 3. Clear caches

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; FLAG=$APP/storage/app/book_location_hotfix_cache_clear_complete.flag; LOG=$APP/storage/logs/laravel.log; if [ ! -f "$FLAG" ]; then cd "$APP" && "$PHP" artisan optimize:clear && touch "$FLAG"; fi >> "$LOG" 2>&1'
```

---

## 4. Smoke checks (production read-only)

In a **new visitor session** on the live widget:

1. `CMS ED ki fee kya hai?` → both structured course fees (₹21,500 and ₹70,000).
2. `I want to buy CMS ED book` → store/purchase answer, **not** course fees.
3. Provide name + mobile with city missing → city question + **Use my location**.
4. During city question ask `What is CMS ED book price?` → book answer, then city capture resumes.
5. Complete city → lead capture completes once.

Optional: Tenant Knowledge → Search debugger for the same queries; confirm `structured_fee_resolver_skipped_reason = book_product_intent_override` on book asks.

---

## 5. If anything fails

Follow `ROLLBACK.md`. Do not attempt database changes to recover.
