# P4D — Tenant Knowledge Administration, Search Diagnostics and Export

## 1. Scope

P4D adds tenant-admin inventory, alias management, private knowledge export, health reporting, unanswered-question review, a deterministic search debugger, and AI counsellor settings for P4B/P4C contact + progressive qualification.

Out of scope: widget redesign, vector DB, auto-publishing AI facts, CRM/WhatsApp API, production deploy/ZIP, destructive FAQ remodel.

## 2. Existing knowledge-admin architecture

Knowledge admin remains Livewire Volt under `resources/views/livewire/tenant/knowledge/` with layout `components.layouts.tenant-knowledge` and nav `components/tenant/knowledge-nav`. Existing CRUD (items, fees, eligibility, documents, import) is unchanged; P4D adds inventory/aliases/health/unanswered/debugger/settings/export tabs and links into existing edit screens.

## 3. Knowledge inventory

`KnowledgeDiagnosticsService::inventory()` paginates tenant-scoped `knowledge_items` with keyword/type/status/site/locale/alias/health/date filters. Foreign `tenant_site_id` values yield empty results. Rows include health-warning flags without loading the full knowledge base into the browser.

Route: `tenant.knowledge.inventory`.

## 4. Alias-management workflow

`KnowledgeAliasAdminService` creates/updates/disables/deletes `knowledge_aliases` using `KnowledgeAliasResolver::normalizeAlias()` (same as P4B). Validation blocks blank aliases, duplicate active same-scope aliases, cross-tenant item links, and site/item scope mismatches. Ambiguous active mappings surface a warning. Disabling an alias immediately excludes it from P4B resolution. Destructive delete requires confirmation in the UI.

Route: `tenant.knowledge.aliases`.

## 5. Export formats

`KnowledgeExportService` supports:

- **CSV** — knowledge records
- **JSON** — full dataset bundle
- **ZIP** — `knowledge-records.csv`, `knowledge-aliases.csv`, `knowledge-sources.csv`, `knowledge-quality-issues.csv`, `unanswered-questions.csv`, `fallback-summary.csv`, `export-summary.json`

Datasets come from `KnowledgeDiagnosticsService::exportDatasets()`.

## 6. Export security

- Auth gate `exportTenantKnowledge` (manage knowledge)
- Tenant/site resolved from auth route context, not trusted body IDs
- Writes only to private `storage/app/private/knowledge-exports/{tenant-uuid}/`
- Filenames use tenant slug/uuid + optional site + date; unsafe path characters stripped
- Excludes API keys, secrets, system prompts, embeddings, other tenants, unrelated lead PII
- Temporary exports expire after ~24 hours
- Download via `tenant.knowledge.export.download` streamed response

## 7. Health-report rules

`healthReport()` counts published/draft/archived, missing aliases, thin answers (&lt;40 chars), duplicate normalised questions, duplicate/ambiguous aliases, missing published versions, stale records (&gt;180 days), missing catalogue source refs, unanswered/fallback metrics, and most-requested entity/intent/location signals from assistant metadata.

Severities: warning, likely_duplicate, possible_conflict, confirmed structural error (reserved).

## 8. Conflict-detection rules

Fee/duration/delivery-mode/location conflicts require **same guessed entity key**, **same field type**, and **incompatible values**. Different numbers on unrelated titles are not conflicts.

## 9. Unanswered-question workflow

Assistant messages with metadata types `knowledge_fallback`, `clarification`, `provider_unavailable`, `handoff_offer` are listed with masked conversation refs. Visitor name/mobile/email are not shown by default. Review status lives in `messages.metadata.knowledge_review`.

## 10. Draft FAQ creation

`UnansweredQuestionReviewService::createDraftFaqFromQuestion()` creates **draft-only** FAQs via `KnowledgeItemService`, preserves tenant/site provenance, does not copy lead PII, and never auto-publishes. Human answer text is required before a meaningful publish later.

## 11. Search-debugger dry-run architecture

`KnowledgeSearchDryRunService::dryRun()` runs query understanding + alias resolve + `PublishedKnowledgeSearchService::searchWithUnderstanding` without a conversation. It compares mutation counts (leads/conversations/messages/ai_runs/aliases/items) before/after and reports any unexpected writes. No provider calls by default.

## 12. Diagnostic scoring display

Candidates show score plus heuristic score reasons (entity_match, intent, tokens). Evidence is grouped by intent; missing intents are listed.

## 13. Progressive lead preview

Debugger uses effective counsellor settings to preview whether progressive qualification would activate after a useful answer and which next field would be asked. It does not create leads.

## 14. Tenant AI settings

`CounsellorSettingsService` stores JSON in `tenant_settings.metadata` and optional `tenant_sites.metadata` under:

- `knowledge_contact`
- `progressive_qualification`

Route: `tenant.knowledge.counsellor-settings`.

## 15. Effective tenant/site setting resolution

**site override → tenant metadata → platform config defaults.** UI shows source labels. `TenantContactResolver` prefers counsellor public contact payload, then widget settings columns, then env/config (still stripping baked IRME-like defaults).

## 16. Authorisation

Gates (via `TenantKnowledgePolicy`):

| Gate | Who |
|------|-----|
| `viewKnowledgeDiagnostics` | active members + super-admin |
| `exportTenantKnowledge` | manage knowledge |
| `manageKnowledgeAliases` | manage knowledge |
| `manageCounsellorSettings` | manage knowledge |
| `reviewUnansweredQuestions` | manage knowledge |
| `createDraftFromQuestion` | manage knowledge |

Public widget routes do not expose diagnostics. Staff can view inventory/debugger but cannot export/manage.

## 17. Audit trail

Uses existing `AuditLogger` + `AuditAction`:

- `knowledge.alias_created|updated|deleted`
- `knowledge.exported`
- `knowledge.question_reviewed`
- `knowledge.draft_from_question`
- `counsellor.settings_updated`

Records tenant, actor, changed field names; no secrets/PII payloads.

## 18. Tenant/site isolation

All queries filter by authenticated tenant. Site IDs must belong to that tenant. Exports and debugger candidates cannot cross tenants. Site-scoped aliases cannot link another site’s restricted knowledge.

## 19. Privacy

Unanswered review masks conversation UUIDs. Exports omit lead PII and conversation bodies. Debugger redacts secrets and does not print system prompts.

## 20. Schema changes

Migration `2026_07_24_160001_add_counsellor_settings_metadata`:

- `tenant_settings.metadata` JSON nullable
- `tenant_sites.metadata` JSON nullable

Reversible. No destructive FAQ migration.

## 21. SQLite migration verification

Testing suite uses disposable SQLite (`APP_ENV=testing`). Migration applies via `RefreshDatabase` in P4D feature tests.

## 22. MySQL/MariaDB migration verification

Local MySQL was unavailable during P4D (`connection refused` on 127.0.0.1:3306) despite XAMPP `mysql.exe` present. **CONDITIONAL PASS** for MySQL readiness.

Later verification plan (disposable DB only):

```text
D:\php83\php.exe -v
mysql --version
mysql -u root -e "CREATE DATABASE p4d_verify_tmp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# point a disposable .env.testing.mysql at p4d_verify_tmp (not app DB)
php artisan migrate --database=mysql --path=database/migrations/2026_07_24_150001_create_knowledge_aliases_table.php
php artisan migrate --database=mysql --path=database/migrations/2026_07_24_150002_add_metadata_to_conversations_table.php
php artisan migrate --database=mysql --path=database/migrations/2026_07_24_160001_add_counsellor_settings_metadata.php
# inspect indexes/FKs; run alias + metadata feature tests against disposable DB
php artisan migrate:rollback --database=mysql --step=3
php artisan migrate --database=mysql --path=... (repeat up)
mysql -u root -e "DROP DATABASE p4d_verify_tmp;"
```

Do not weaken MySQL schema for SQLite.

## 23. Focused tests

`tests/Feature/Knowledge/KnowledgeAdminDiagnosticsTest.php` covers inventory isolation, aliases, export safety, health/conflicts, unanswered/draft, debugger dry-run, settings validation, auth.

Manual checklist: `KnowledgeAdminDiagnosticsManualQaChecklistTest.php` (skipped `@group manual`).

## 24. Full-suite results

Recorded in the P4D commit report after `artisan test` with `APP_ENV=testing`.

## 25. Manual QA

Fixture-only matrix (expected: authorised tenant data only; no production):

1. View published FAQs in inventory  
2. Filter by site  
3. Filter without aliases  
4. Create course alias  
5. Test alias in Search Debugger  
6. Disable alias → stops resolving  
7. Multi-intent question  
8. Separate fee/admission/location evidence  
9. Review fallback question  
10. Create draft FAQ (stays draft)  
11–13. Export CSV/JSON/ZIP  
14. Confirm other tenant absent  
15–16. Configure support email + progressive fields  
17. Reject `javascript:` enquiry URL  
18. Direct diagnostic access as unauthorised user → denied  
19. Mobile layout  
20. Public widget cannot access diagnostics  

## 26. Known limitations

- Unanswered aggregation uses SQL/json extract and may paginate conservatively
- Conflict detection is heuristic (title/body pattern), not semantic NLP
- Site-restricted membership pivot is not present; site isolation is enforced via owned site IDs and item/alias site scope
- MySQL migration verify pending local service
- Provider-generated debugger preview intentionally omitted

## 27. Release prerequisites

- P4B/P4C/P4D automated suites green on SQLite testing
- Disposable MySQL/MariaDB migrate up/down/up for P4B+P4D migrations
- Manual QA matrix on fixtures
- No production ZIP/deploy from this phase
