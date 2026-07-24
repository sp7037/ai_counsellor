# P4F — Production Release Package

## 1. Production baseline

| Item | Value |
|------|--------|
| Expected live commit | `314624b811afa18148e15dea43508658036c56df` |
| Release name | P3 widget-window behaviour |
| Confirmed ancestor of P4E | yes (`git merge-base --is-ancestor`) |
| App root | `/home2/irmein/ai.srworlds.in` |
| Domain | `https://ai.srworlds.in` |
| PHP | `/opt/cpanel/ea-php83/root/usr/bin/php` |

Recorded in `documents/audits/P4A_AI_KNOWLEDGE_LEAD_AUDIT.md` and deployment docs using the same app path/PHP.

## 2. Target commit

`d4af839e3e812acea94655027c8e50c6114d69a5` (`codex/p4e-release-readiness`)

## 3. Release scope

Upgrade production from **P3** through **P4A–P4E**:

- P4A audit tooling (CLI retained)
- P4B contextual knowledge retrieval + aliases + conversation metadata
- P4C progressive lead qualification
- P4D tenant knowledge admin / diagnostics / export / settings
- P4E MariaDB `widget_sessions.expires_at` ON UPDATE fix

## 4. Runtime changes

51 runtime files (29 ADD, 22 MODIFY, 0 DELETE) covering services, models, policies, config, migrations, routes, and Livewire Volt knowledge-admin views.

## 5. Migrations

See `P4F_RELEASE_MIGRATIONS.txt` (four `2026_07_24_*` migrations). Additive except expires_at MODIFY. No FAQ/lead/conversation row deletes; aliases not auto-seeded; no IRME seeds.

## 6. MySQL/MariaDB evidence

- Local: MariaDB **10.4.32** @ `127.0.0.1:3310`
- P4E readiness doc + P4F re-check: `migrate:fresh` on disposable DB; `expires_at` Extra has **no** `on update`
- Focused suite: **53 passed / 251 assertions** (`phpunit.mysql.xml` against disposable `ai_counsellor_p4f_tests_qa`)

## 7. SQLite evidence

`APP_ENV=testing` full suite: **667 tests, 664 passed, 3 skipped, 2417 assertions**

## 8. Security and tenant isolation

- Diagnostics/export gated; no public widget diagnostic routes
- Exports exclude secrets / other tenants
- Cross-tenant alias/item linking rejected in application services
- Automated isolation tests included in MySQL focused suite

## 9. P4B retrieval behaviour

Alias normalisation, multi-intent retrieval, staged fallback, conversation knowledge context — covered by `ContextualKnowledgeRetrievalTest` and related suite.

## 10. P4C lead-capture behaviour

Progressive one-field qualification, mobile normalisation (reject fee/year), name guards — `ProgressiveLeadQualificationTest`.

## 11. P4D admin tools

Inventory, aliases, health, unanswered, debugger dry-run, export, counsellor settings — `KnowledgeAdminDiagnosticsTest`.

## 12. P4E widget-session correction

Removes MariaDB `ON UPDATE CURRENT_TIMESTAMP` on `widget_sessions.expires_at` so multi-turn sessions stay authenticated after `touch()`.

## 13. Package contents

Top-level in ZIP (no nested project folder): `app/`, `config/`, `database/migrations/`, `resources/`, `routes/`.

## 14. Excluded files

tests, phpunit configs, documents, database/qa, backups, SQL dumps, `.env*`, storage, vendor, node_modules, `.git`, logs, secrets.

## 15. Asset / vendor decision

| Area | Decision |
|------|----------|
| Frontend (`resources/js`, `css`, `vite`, `public/build`) | **Unchanged** vs P3 → **no Vite rebuild**; existing production assets remain |
| Composer (`composer.json` / `composer.lock`) | **Unchanged** vs P3 → **do not replace vendor** |

## 16. ZIP filename

`ai-counsellor-p4-intelligence-leads-knowledge-production-20260724.zip`

## 17. ZIP size

120 324 bytes

## 18. ZIP SHA-256

`183a59bc68bbbf8985048ab810a54a1108e3220624729e319d62f7fe5f39c2be`

## 19. File manifest

`P4F_RELEASE_FILE_MANIFEST.txt` (path, ADD/MODIFY, size, SHA-256, commit, reason).  
Deletions required: **none**.

## 20. cPanel deployment summary

See `P4F_CPANEL_DEPLOYMENT.md`: backup → upload/extract → short maintenance → migrate → optimize:clear + config/route/view/event cache → verify → remove cron.

## 21. Post-deployment configuration

`P4F_IRME_CONFIGURATION_CHECKLIST.md` — contacts, progressive fields, human-confirmed aliases, course knowledge, debugger questions.

## 22. Smoke-test summary

`P4F_POST_DEPLOYMENT_QA.md`. Local automated functional QA completed; **visual browser layout** of admin UI remains an operator check.

## 23. Rollback

`P4F_ROLLBACK_PLAN.md` — prefer full file + DB backup restore; avoid blind `migrate:rollback`.

## 24. Remaining operator actions

1. Upload ZIP + extract on cPanel  
2. Run one-time protected cron(s)  
3. Remove temporary crons  
4. Complete IRME configuration checklist  
5. Complete production post-deployment QA (including visual)  

## 25. Final packaging verdict

**PASS for packaging** — runtime ZIP verified (51 files, migrations present, no secrets/tests/backups, syntax clean, no nested root).  
**Not deployed** from this phase.
