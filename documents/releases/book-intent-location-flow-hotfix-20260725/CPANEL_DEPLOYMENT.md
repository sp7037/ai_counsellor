# Book Intent + Location + Visitor Name Hotfix (cPanel)

**Application root:** `/home2/irmein/ai.srworlds.in`
**Package:** `ai-counsellor-book-intent-location-flow-hotfix-20260725.zip`
**SHA-256:** `CB0FFCEB513BB966B7FA9A019D74E68331322AA6210B01261AAC5DFD09BBE09D`
**Commit:** `eec2669f2cf9bfadf4f3d622a041d3acda7a31a8`

Do **not** deploy automatically. Do **not** replace `.env` / `vendor`. Do **not** modify the production database. No migrations.

## 1. Backup current files from FILE_MANIFEST.txt

## 2. Upload and extract `ai-counsellor-book-intent-location-flow-hotfix-20260725.zip` preserving paths into the application root

## 3. Clear caches

```text
/bin/sh -c 'APP=/home2/irmein/ai.srworlds.in; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; cd "$APP" && "$PHP" artisan optimize:clear'
```

## 4. Smoke checks (new visitor session)

1. `CMS ED ki fee kya hai?` → both course fees.
2. `I want to buy CMS ED book` → store answer, not fees.
3. Name then mobile with city missing → city + Use my location.
4. Reply `Salauddin` after name ask → must **not** ask name again; ask mobile.
5. During city ask: `What is CMS ED book price?` → book answer, then city resumes.
6. Complete city → lead completes once.
7. Reload page → confirmed fields preserved; continue from next missing field.
8. Handoff CTA may stay available in same eligible conversation but must not suppress AI/book answers or re-ask known fields.

## 5. Rollback

Follow `ROLLBACK.md`.
