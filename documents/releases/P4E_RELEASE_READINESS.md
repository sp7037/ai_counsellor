# P4E — MySQL Migration Verification and Release-Readiness Gate

## 1. Starting checkpoint

| Item | Value |
|------|--------|
| Branch created from | `codex/p4d-knowledge-admin-diagnostics` |
| Commit | `81347ad58a1ab63591e82089132d1cfdaabdbfb7` |
| Parent | `a748339845da2567bb01f0567398472d3c0ba9f6` |
| P4E branch | `codex/p4e-release-readiness` |
| P4A baseline commit (worktree) | `99c5771d87f1676c461998ffe1b86f7e24a7b690` |

## 2. Environment

- Project: `D:\xampp\htdocs\ai_counsellor`
- Local DB host: `127.0.0.1`
- XAMPP MySQL port: **3310** (configured in `D:\xampp\mysql\bin\my.ini`)
- Username: `root` (local, no password)
- Normal app database (`ai_counsellor`) was **not** used for destructive tests
- Excluded backup/SQL dump files were **not** opened

## 3. PHP version

```text
D:\php83\php.exe -v
PHP 8.3.31 (cli) (built: May 5 2026 17:23:34) (ZTS Visual C++ 2019 x64)
```

## 4. MySQL/MariaDB version

```text
D:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3310 -u root -e "SELECT VERSION();"
10.4.32-MariaDB
```

Port confirmation: `@@port = 3310`, charset `utf8mb4`, collation `utf8mb4_general_ci` (server); disposable DBs created with `utf8mb4_unicode_ci`.

## 5. Connectivity diagnosis

P4D reported `Can't connect ... 10061` because probes used **port 3306**.

Non-destructive findings:

| Check | Result |
|-------|--------|
| `netstat` `:3310` | LISTENING (pid 4428 `mysqld`) |
| `netstat` `:3306` | nothing |
| `mysqladmin -h 127.0.0.1 -P 3310 -u root ping` | `mysqld is alive` |
| `mysql -h 127.0.0.1 -P 3310 -u root -e "SELECT VERSION();"` | `10.4.32-MariaDB` |
| `D:\xampp\mysql\bin\my.ini` | `port=3310` |

**Root cause of prior CONDITIONAL PASS:** wrong TCP port, not a dead service.

## 6. Disposable database names

Exact commands:

```sql
CREATE DATABASE ai_counsellor_p4e_baseline_qa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE ai_counsellor_p4e_upgrade_qa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE ai_counsellor_p4e_tests_qa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

| Database | Role |
|----------|------|
| `ai_counsellor_p4e_baseline_qa` | P4A-only schema + fixture data (frozen baseline) |
| `ai_counsellor_p4e_upgrade_qa` | Clone of baseline → P4B/P4D/P4E upgrade + up/down/up |
| `ai_counsellor_p4e_tests_qa` | Clean `migrate:fresh` + MySQL PHPUnit |

Not used: `ai_counsellor`, `irmein`, `irmein_ai_counsellor`, production DBs.

## 7. Baseline creation

1. Temporary worktree: `D:\xampp\htdocs\ai_counsellor_p4e_baseline_wt` at `99c5771` (P4A).
2. Vendor junction to main `vendor/`.
3. `php artisan migrate --force` against `ai_counsellor_p4e_baseline_qa`.
4. Confirmed **absent**: `knowledge_aliases`, `conversations.metadata`, `tenant_settings.metadata`, `tenant_sites.metadata`.
5. Seeded fixture-only data via query-builder script (two tenants, four sites, published FAQs, conversations, messages, leads). **No production SQL import.**

Baseline counts: tenants=2, sites=4, settings=2, knowledge_items=4, conversations=2, messages=4, leads=2.

Worktree removed after verification.

## 8. Upgrade-path migration evidence

```text
mysqldump baseline_qa | mysql upgrade_qa
php artisan migrate --force   # from P4E branch, DB=upgrade_qa
```

Only pending migrations applied (batch 2):

1. `2026_07_24_150001_create_knowledge_aliases_table`
2. `2026_07_24_150002_add_metadata_to_conversations_table`
3. `2026_07_24_160001_add_counsellor_settings_metadata`
4. `2026_07_24_170001_fix_widget_sessions_expires_at_auto_update` (P4E fix — see §23)

Pre-upgrade conversation UUIDs remained after upgrade. Tenant/knowledge/message counts unchanged.

## 9. Clean-install migration evidence

```text
DROP/CREATE ai_counsellor_p4e_tests_qa
php artisan migrate:fresh --force
```

Exit 0. All P4B/P4D/P4E migrations Ran in batch 1. InnoDB engines confirmed for core tables.

## 10. information_schema evidence

### knowledge_aliases columns (upgrade DB)

| Column | Type | Null | Notes |
|--------|------|------|-------|
| id | bigint unsigned | NO | PK AI |
| uuid | char(36) | NO | UNIQUE |
| tenant_id | bigint unsigned | NO | FK → tenants.id RESTRICT |
| tenant_site_id | bigint unsigned | YES | app-enforced ownership |
| knowledge_item_id | bigint unsigned | YES | FK → knowledge_items.id NULL ON DELETE |
| canonical_label | varchar(200) | NO | |
| alias | varchar(200) | NO | |
| alias_normalized | varchar(200) | NO | |
| locale | varchar(16) | YES | |
| status | varchar(20) | NO | default `active` |
| priority | smallint unsigned | NO | default 100 |
| created_at / updated_at | timestamp | YES | |

### Indexes

- `PRIMARY (id)`
- `knowledge_aliases_uuid_unique (uuid)`
- `ka_tenant_status_norm_idx (tenant_id, status, alias_normalized)`
- `ka_tenant_site_idx (tenant_id, tenant_site_id)`
- `ka_tenant_site_alias_idx (tenant_id, tenant_site_id, alias_normalized)`
- `knowledge_aliases_knowledge_item_id_foreign`

### Foreign keys

- `tenant_id` → `tenants.id`
- `knowledge_item_id` → `knowledge_items.id`

## 11. Foreign keys and indexes

Verified via `information_schema.KEY_COLUMN_USAGE` and `STATISTICS` on both upgrade and clean-install DBs. Composite tenant/site alias uniqueness remains **application-enforced** (by design; overlapping scopes may be ambiguous for clarification).

## 12. JSON-column compatibility

MariaDB 10.4 stores Laravel `json()` columns as `longtext`. Confirmed present and nullable on:

- `conversations.metadata`
- `tenant_settings.metadata`
- `tenant_sites.metadata`

Application round-trip of JSON arrays/objects succeeded in representative checks.

## 13. Up/down/up verification

On `ai_counsellor_p4e_upgrade_qa`:

```text
migrate:rollback --step=4 --force
# knowledge_aliases gone; metadata columns gone; baseline row counts intact
# widget_sessions.expires_at Extra restored to ON UPDATE (down symmetry)
migrate --force
# all four 2026_07_24_* migrations re-applied; expires_at ON UPDATE removed again
```

No manual repair required. Historical tables and baseline tenants/conversations/knowledge rows remained intact across rollback (alias rows correctly dropped with table).

## 14. MySQL-backed test results

Config: `phpunit.mysql.xml` → `DB_HOST=127.0.0.1`, `DB_PORT=3310`, `DB_DATABASE=ai_counsellor_p4e_tests_qa`, `APP_ENV=testing`.

```text
D:\php83\php.exe vendor\bin\phpunit -c phpunit.mysql.xml
result=passed tests=53 passed=53 assertions=251
```

Includes: P4B contextual retrieval, site isolation, P4D admin/diagnostics/export, P4C progressive lead, widget session expiry regression.

### Representative MySQL behaviour script (upgrade DB)

16/16 PASS: tenant isolation, site alias scope, duplicate rejection, disabled alias, conversation/settings metadata round-trip, site override, cross-tenant item rejection (app), Unicode/long alias, FAQ retrieval.

## 15. SQLite full-suite result

```text
$env:APP_ENV='testing'; D:\php83\php.exe artisan test
result=passed tests=667 passed=664 skipped=3 assertions=2417
```

## 16. Functional smoke checks

Covered by automated MySQL + SQLite suites (widget fee/alias/follow-up/progressive capture/export/debugger dry-run/settings validation/auth denial). Routes confirmed:

- `tenant.knowledge.inventory`
- `tenant.knowledge.search-debugger`
- No widget public routes for diagnostics/export/aliases/health/unanswered/settings

## 17. Visual/manual checks actually performed

**Not performed in browser automation** in this phase (no authenticated browser session driven). Functional behaviour evidenced via PHPUnit/HTTP feature tests and artisan/MySQL probes only.

## 18. Checks still requiring user confirmation

1. Visual mobile layout of P4D admin screens.
2. Live Search Debugger UX walkthrough in browser.
3. ZIP export download in a real browser download manager.
4. Post-deploy IRME tenant content configuration (aliases + knowledge facts) — see §19–20.
5. Production cPanel migrate via protected cron (operator action) — see §21.

## 19. IRME tenant configuration checklist

Do **not** bake IRME values into migrations or shared services. After deploy, configure in tenant admin:

### A. Contact settings

- [ ] Support email
- [ ] WhatsApp / contact number (validated)
- [ ] Enquiry URL (`https` only)
- [ ] Contact-after-failures threshold (1–10)
- [ ] Enabled channels: email / WhatsApp / enquiry URL
- [ ] Optional human-help wording

### B. Progressive qualification

- [ ] Enabled
- [ ] Required fields (default: full_name, mobile)
- [ ] Optional fields + field order
- [ ] Re-ask interval
- [ ] Contact-ready definition
- [ ] Email / preferred-contact-time required flags as needed

### C. Initial aliases (human-confirmed only)

Examples for operators to confirm before creating (not auto-seeded):

- CMS ED / CMS & ED / CMS-ED / CMSED
- CCH
- Full course names matching published FAQs
- Verified common visitor spellings

### D. Knowledge gaps to verify before go-live

Fee, eligibility, duration, admission, documents, delivery mode, online study vs online admission, practical/contact sessions, examination, physical centres, cities without centres, certification, refund/cancellation, source + verification date.

### E. Search debugger acceptance questions (examples)

1. `Cms ed fee`
2. Multi-intent fee + admission + city
3. `Mujhe cch krna h`
4. Follow-up `Kya fee h`
5. Location with active course context
6. Unknown abbreviation
7. First miss clarification
8. Repeated failure handoff threshold behaviour

## 20. Knowledge/alias configuration checklist

- [ ] Inventory shows only this tenant’s published FAQs
- [ ] Aliases created and verified in Search Debugger
- [ ] Disable alias → stops resolving
- [ ] Site-scoped aliases do not leak across sites
- [ ] Health report reviewed; conflicts treated as warnings only
- [ ] Unanswered queue queue triaged; draft FAQs remain draft until human publish
- [ ] Export CSV/JSON/ZIP contains only this tenant
- [ ] Site overrides resolve with correct source labels

## 21. Production migration plan

**Do not execute from this phase.** cPanel shared hosting may lack SSH; use a temporary protected cron Artisan invocation if needed.

1. **Backup:** full DB dump + file backup before migrate.
2. **Maintenance:** enable maintenance mode if visitor traffic must pause briefly.
3. **PHP path placeholder:** `/usr/local/bin/php` or host-specific PHP 8.3 CLI; app path e.g. `/home/USER/ai_counsellor` (replace USER).
4. **Migrate:**
   ```text
   php artisan migrate --force
   ```
   Expected new migrations (if not yet applied):
   - `2026_07_24_150001_create_knowledge_aliases_table`
   - `2026_07_24_150002_add_metadata_to_conversations_table`
   - `2026_07_24_160001_add_counsellor_settings_metadata`
   - `2026_07_24_170001_fix_widget_sessions_expires_at_auto_update`
5. **Caches (if used in prod):**
   ```text
   php artisan config:clear
   php artisan cache:clear
   php artisan view:clear
   php artisan route:clear
   ```
6. **Frontend assets:** no P4E asset rebuild required if prior P4D assets already deployed.
7. **Scheduler:** restart only if host requires cron refresh after maintenance.
8. **Schema verify:** confirm `knowledge_aliases` exists; `conversations.metadata`, `tenant_settings.metadata`, `tenant_sites.metadata` exist; `SHOW COLUMNS FROM widget_sessions LIKE 'expires_at'` Extra does **not** contain `on update`.
9. **Rollback limitations:** rolling back drops `knowledge_aliases` and metadata columns — only with fresh backup and maintenance window; do not rollback casually on live traffic.
10. **Smoke:** widget greeting; fee alias question; second message in same session (auth must remain 200); tenant inventory login; export permission denial for staff.
11. **Remove temporary cron** migration entries immediately after success.
12. **Restore:** import DB backup + redeploy previous release code if migrate fails.

**Do not** create a public web-accessible migration PHP script. **Do not** put secrets in cron examples.

## 22. Backup and rollback plan

- Pre-migrate: mysqldump / cPanel backup of production schema+data.
- Failed migrate: restore dump; clear caches; verify widget session still works.
- Successful migrate with defect: fix-forward preferred; rollback only with downtime and confirmed backup.

## 23. Files changed (P4E)

| File | Reason |
|------|--------|
| `database/migrations/2026_07_24_170001_fix_widget_sessions_expires_at_auto_update.php` | Remove MariaDB `ON UPDATE` on `widget_sessions.expires_at` |
| `tests/Feature/Widget/WidgetSessionExpiresAtMysqlTest.php` | Regression: second widget message stays authenticated; schema Extra assertion on MySQL |
| `phpunit.mysql.xml` | Disposable MySQL focused suite harness |
| `documents/releases/P4E_RELEASE_READINESS.md` | This report |

### Defect fixed

**Failing command/tests:** MySQL progressive multi-turn widget tests → HTTP 401 `Invalid or expired session` on second message.

**Exact cause:** `widget_sessions.expires_at` created as `timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()`. `WidgetSessionService::touch()` updates `last_used_at`, MariaDB resets `expires_at` to NOW(), then `findByToken` (`expires_at > now()`) fails.

**Fix:** new migration strips `ON UPDATE` on MySQL/MariaDB only. SQLite unchanged.

## 24. Remaining risks

- Production PHP/MariaDB minor version differences vs local 10.4.32 — re-check `expires_at` Extra after migrate.
- IRME content/alias configuration still human-owned.
- Visual mobile QA not automated.
- cPanel cron migrate must be operator-executed and removed promptly.
- Application-level alias uniqueness (no DB unique on normalised alias+canonical) remains by design.

## 25. Release verdict

**CONDITIONAL PASS**

PASS criteria met for MySQL connectivity, upgrade path, clean install, up/down/up, indexes/FKs, JSON metadata, MySQL focused tests, SQLite full suite, and the session TTL isolation fix.

Conditional because:

- Browser visual/manual QA still requires the user (§18).
- IRME tenant content/configuration is a post-deploy content task (§19–20), not a schema blocker.

Not FAIL: MySQL is available and verified; migration blockers resolved.

**Do not deploy from this phase. Do not create a production ZIP in this phase.**
