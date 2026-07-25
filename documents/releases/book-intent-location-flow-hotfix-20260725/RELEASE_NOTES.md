# Release notes — book-intent-location-flow-hotfix-20260725

**Commit:** `eec2669f2cf9bfadf4f3d622a041d3acda7a31a8`
**Branch:** `cursor/book-intent-location-flow-fix`
**Baseline:** IRME bulk-import live-matching hotfix (`161ba5f` / `43552d9`)

## Fixes

1. **CMS ED book / product queries no longer return course fees**
2. **Required city/location capture is not skipped after name + mobile**
3. **Visitor name personalisation vs lead-capture mismatch**
   - Confirmed name (e.g. `Salauddin`) is resolved via `VisitorProfileResolutionService`
   - Bare-name replies and leading-name forms are captured safely
   - Personalisation and next-field selection share one profile source
   - `Thank you, Salauddin` + `May I know your name?` in the same reply is blocked
   - Handoff eligible vs requested distinguished; CTA persistence does not alter next-field logic

## Debugger fields

detected intent, explicit/canonical course, structured resolver, fee skip reason, store-link/book knowledge, resolved visitor name/mobile/city + sources, next missing required field, lead complete, handoff eligible/requested, restored session, conversation restarted.
