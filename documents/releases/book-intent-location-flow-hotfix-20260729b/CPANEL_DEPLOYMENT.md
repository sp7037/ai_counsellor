# Book / Location / Class-12 Hotfix — 2026-07-29b

## Fixes
1. Bare `cms ed book` now maps to book_purchase (store link / book FAQ, not course fee / fallback)
2. Use my location returns AI thank-you + next qualification question (not green-only notice)
3. After city: ask 12th passing year, then 12th subjects
4. Location not re-asked once captured
5. Does **not** ship `public/build/manifest.json` (avoids CSS outage)

## Commit
45770bf3b40bcb30257c54feb4cde08d76e65a21

## Upload
Extract over app root. Do not replace `.env`, `vendor/`, or `manifest.json`.
Then: `php artisan optimize:clear` and hard refresh.

## Package
- Size: 101674
- SHA-256: CB5C3778D88C33BC1DB2BB461BC531F1B94203CD6461E50BE10FBF17F65C123E
