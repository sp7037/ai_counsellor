# Release notes — book intent / location / name (8c53d0b)

## Fixes
1. Book/product queries no longer route to StructuredFeeResolver course fees
2. Required city capture resumes with Use my location chip
3. Visitor name personalisation and lead next-field share one profile source

## Deploy safety
- Does not ship `public/build/manifest.json` (root cause of prior blank page)
- Ships only matched PHP + `widget.js`

## Tests
PHPUnit filter BookIntentFeePrecedenceTest|LocationCaptureRequiredFieldsTest|VisitorNameCaptureConsistencyTest → 28 passed
