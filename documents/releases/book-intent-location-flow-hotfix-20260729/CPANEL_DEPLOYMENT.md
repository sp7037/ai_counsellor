# Book Intent + Location + Name Hotfix — 2026-07-29

## Why the earlier deploy broke the site
The 2026-07-25 hotfix ZIP included `public/build/manifest.json` which pointed CSS to `app-DQGvc-VA.css`, but did **not** include that CSS file. Production then requested a missing hashed CSS → logo-only / unstyled page. Hard refresh cannot fix a 404.

This package intentionally **excludes** `manifest.json` and all CSS assets. Only `public/build/widget.js` is included from the build folder.

## Commit
- Branch: `cursor/book-intent-location-flow-fix`
- Tip: `8c53d0bee522f31f800f29d3a9d2273003efd8df` (8c53d0b)
- Base: `161ba5f` (IRME live-matching hotfix)

## Upload
1. Extract over app root `/home2/irmein/ai.srworlds.in` (preserve paths)
2. Do **not** replace `.env`, `vendor/`, or `public/build/manifest.json`
3. `php artisan optimize:clear`
4. Hard refresh widget + site

## Verify after deploy
- Book query (`I want to buy CMS ED book`) must not return course fees
- Required city should show **Use my location**
- Name personalisation must not re-ask for name in same turn
- Homepage CSS still loads (`/build/assets/app-DQGvc-VA.css` = 200)

## Package
- ZIP: `ai-counsellor-book-intent-location-flow-hotfix-20260729.zip`
- Size: 98183 bytes
- SHA-256: ED3B915A5F9DF0D55E84E840336A398EB1ACCC62F1350EC7B0DF5ADA1290F3B6
