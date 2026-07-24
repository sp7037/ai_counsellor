# P4A — Read-Only AI Retrieval, Knowledge-Base and Lead-Capture Audit

- Branch: `codex/p4a-ai-knowledge-lead-audit`
- Base commit: `314624b811afa18148e15dea43508658036c56df` (parent `02fbea64006bdd41eac78965cc1c6ed303effa76`) — verified before any edit
- Working tree at start: clean tracked tree; untracked only backups / live SQL dump (excluded from content reading during architecture review)
- PHP: `D:\php83\php.exe` **8.3.31**
- Audit type: static code + schema audit, SELECT-only SQL script, read-only artisan exporter, and SELECT-only runs against a **local QA copy** of the 2026-07-14 live dump (`ai_counsellor_p4a_qa`). **No production host touched, no migrations run on the app DB, no live configuration changed, nothing deployed.**

---

## A. Verdict

| Area | Verdict | One-line reason |
|---|---|---|
| Tenant isolation | **PASS** | Retrieval, leads, conversations and P3 composite FKs enforce `tenant_id` (+ site) scoping; covered by existing isolation tests. |
| Knowledge inventory availability | **CONDITIONAL PASS** | IRME QA dump: **96 published FAQs**, all searchable (`status=published` + `current_version_id` set); no structured alias table; `courses` catalogue empty; `knowledge_fees` empty (fees live only in FAQ text). |
| Search consistency | **FAIL** | AND-of-all-tokens LIKE matching + 120-char truncation: same fee fact found for `"Cms ed fee"` (5 hits) and missed for the long CMS ED + Kakinada query (0 hits) — reproduced against QA data. |
| Context retention | **FAIL** | No course/topic slot; follow-ups still AND-require current tokens; Roman-Hindi `"Kya fee h"` → 0 hits even when CCH fee exists; short-follow-up fallbacks with prior course mentions: **16** in dump window. |
| Fallback policy | **FAIL** | Full email/WhatsApp/enquiry-form contact block on first retrieval miss; **56** assistant fallback bodies / **33** fallback conversations / **21** conversations whose first assistant reply was fallback; handoff “≥2 fallbacks” check is dead (role mismatch). |
| Lead capture | **FAIL** | Of **38** IRME leads: only **2** real names, **5** mobiles, **0** emails, **4** locations, **3** course fields; progressive counselling is MBBS-abroad-only. |
| Export readiness | **PASS** | `ai:knowledge-audit --read-only` exported the required CSVs/JSON against the QA copy (chunks N/A — no chunk tables). |

---

## B. Exact root causes (observed failures A–I)

All code references are to commit `314624b`. Retrieval behaviour was **reproduced** against tenant `irme001` (id 5) in `ai_counsellor_p4a_qa`.

### A. "Cms ed fee" succeeds
`app/Services/Knowledge/PublishedKnowledgeSearchService.php`
- `searchTokens()` (lines 563–590) → `[cms, ed, fee]`.
- `searchPublishedQuery()` (lines 132–170): phrase LIKE **or** AND-of-every-token on `knowledge_versions.title`/`body` (lines 148–157).
- QA reproduction: **5 hits**, top title `What is the fee for Primary Health Care (CMS ED)?` (body contains INR 21,500 / 70,000). Fee ranking boost at line 411 (`+50`).

### B. The long CMS ED query fails on the same fact
Same file:
1. **Query truncation** — lines 45–46: `mb_substr(..., config('knowledge.max_search_query_length', 120))` (`config/knowledge.php` line 8). Observed length **124**; truncated to `…college address in Kaki` (Kakinada cut).
2. **AND-token explosion** — remaining tokens include `includes`, `process`, `college`, `address`, `kaki…`; lines 148–157 require **every** token in one record. No FAQ contains that set → **0 hits** (reproduced).
3. Empty knowledge → `AiPromptBuilder::knowledgeBlock()` (lines 177–196) + `WidgetKnowledgeFallbackHelper::toPromptBlock()` / `fallbackInstruction()` (lines 50–75 / 77–89) → gap / contact reply despite fee FAQ id 37 / 83 existing.
- `stripTopicFillerTokens()` (lines 630–638) does not strip `includes` / `process` / `address`. OR-mode (`matchAnyToken`) only for affirmation-topic re-queries (lines 89–91).

### C. "Mujhe cch Krna h" → generic fallback
- `STOP_WORDS` (lines 23–35) English-only → tokens `[mujhe, cch, krna]` (`h` dropped: length &lt; 2, line 572). AND requires `mujhe`/`krna` in body → **0 hits** (reproduced).
- CCH fee **is published** (item 86, INR 10,900); bare `"CCH"` / `"cch fee"` return 5 hits — content present, Roman-Hindi wrapper fails retrieval.
- `normalizeSearchToken()` (lines 592–602) has no Roman-Hindi map.
- `ConversationalIntentHandler::classify()` (`app/Services/Widget/ConversationalIntentHandler.php` lines 41–97) English greetings only.

### D. Follow-up "Kya fee h" ignores CCH context
- Tokens `[kya, fee]` — `kya` not a stop word → AND fails → **0 hits** (reproduced).
- Short-follow-up path (`isShortFollowUp()` 430–437, `contextTokensFromConversation()` 543–558) adds context as an OR-group (159–168) but **still AND-requires current tokens** (148–157).
- `ChatLeadExtractionService::extractFromMessage()` (154–162) / `detectProgrammeInterest()` (340–359) know MBBS family + CMS ED only — **CCH never stored** as `programme_interest`.
- Affirmation topic reuse (`isAffirmationOnly()` 439–445, `topicSearchQueryFromAssistantPrompt()` 447–484) English yes/ok only — `"Kya fee h"` bypassed.

### E. "Fee, college place" → generic fallback
- Tokens `[fee, college, place]` AND-matched → **0 hits** (reproduced). No multi-intent split; no “which course?” branch in `ConversationService::addVisitorMessage()` (58–371).

### F. "Dhanbad mai ye course h kya" → generic fallback
- Tokens include Roman-Hindi function words → AND fails → **0 hits**. QA knowledge: **0** rows mention Dhanbad / Dibrugarh / Kakinada. Location FAQ (item 50) lists only Deoband / Jungpura. City extraction is English-only (`ChatLeadExtractionService` 223–231).

### G. "Dibrugarh hai" → generic fallback
- Tokens `[dibrugarh, hai]` → **0 hits**. No active-course conversation state; no clarification branch.

### H. Contact/enquiry-form fallback on first failed search
1. Empty knowledge → `fallbackInstruction()` (`WidgetKnowledgeFallbackHelper.php` 77–89) forces email + WhatsApp + enquiry URL bullets.
2. Provider/knowledge miss path → `ConversationService::buildKnowledgeFallbackReply()` (588–604) → `reply()` (91–106) — same full contact block, first miss.
3. Escalation dead: `HandoffPromotionService::isAiFallbackReply()` (121) and `repeatedFallbackCount()` (107–117) filter `MessageRole::System`, but fallbacks are stored as `MessageRole::Assistant` (`ConversationService` 298–341).

### I. Lead rows exist but qualification fields stay empty
1. Auto-create after engagement (`ChatLeadExtractionService::shouldEnsureLeadForEngagement()` 308–320); placeholder name `Visitor`/`Unknown` (`LeadNameGuard::storedName()` ~124–127).
2. `CounsellingFlowHelper::isMbbsAbroadEnquiry()` (400–418) gates progressive qualification — CMS ED / CCH never enter it.
3. `WidgetContactCaptureHelper` only appends prompt instructions; static fallback replies omit the question while asked-field bookkeeping may still run (`ConversationService` 344–355).
4. Extraction regexes English-only (name / “from|based in|i live in”).

---

## C. Database schema inventory

Verified from migrations at `314624b`. **No chunk tables and no embedding/vector/FULLTEXT indexes.** Retrieval is LIKE on `knowledge_versions.title`/`body`.

| Table | PK | Tenant / site | Key columns (nullable `?`) | Indexes (beyond PK/uuid) | FKs / delete | Model / service | Tenant isolation |
|---|---|---|---|---|---|---|---|
| `knowledge_items` | id | `tenant_id`, `tenant_site_id?` composite FK | type, status, locale, title, draft_*, current_version_id?, catalogue FKs?, published_at?, archived_at? | (tenant_id,status,type), (tenant_id,locale), (tenant_id,tenant_site_id) | version nullOnDelete; site composite | `KnowledgeItem` / `PublishedKnowledgeSearchService` | Yes |
| `knowledge_versions` | id | `tenant_id` | knowledge_item_id, version_number, title, body, content_checksum, published_at, published_by? | unique(item,version), (tenant_id,item) | item restrict | `KnowledgeVersion` | Yes |
| `documents` | id | `tenant_id` | knowledge_item_id?, display_name, storage_path, mime, size, checksum, status | (tenant_id,item) | item nullOnDelete | `KnowledgeDocument` | Yes |
| `knowledge_fees` | id | `tenant_id` | label, fee_type, amounts, currency, links?, status | (tenant_id,status) | links nullOnDelete | `KnowledgeFee` | Yes — **never joined by search** |
| `knowledge_imports` (+rows) | id | `tenant_id` | status, filename, row counts | — | — | `KnowledgeImport` | Yes |
| `tenant_sites` | id | `tenant_id` | name, status, is_default | unique(tenant_id,id) | composite parent | `TenantSite` | Yes |
| `visitors` | id | `tenant_id` | fingerprint_hash?, seen timestamps | (tenant_id,fingerprint) | — | `Visitor` | Yes |
| `conversations` | id | `tenant_id`, `tenant_site_id?` | visitor_id, lead_id?, mode, status, channel, origin_domain?, handoff fields? | tenant-prefixed indexes | visitor restrict | `Conversation` / `ConversationService` | Yes |
| `messages` | id | `tenant_id` | conversation_id, role, body, metadata JSON? | (conversation_id,created_at) | conversation restrict | `Message` | Yes |
| `widget_sessions` | id | `tenant_id`, `tenant_site_id?` | conversation_id, visitor_id, widget_key_id, token_hash, expires_at | (token_hash,expires_at) | restrict | `WidgetSession` | Token/origin resolved |
| `leads` | id | `tenant_id`, `tenant_site_id?` | full_name (NOT NULL, often placeholder), mobile?, email?, location?, programme/service_interest?, stage, score, metadata JSON?, soft-delete | tenant unique refs + indexes | conversation nullOnDelete | `Lead` / `ChatLeadExtractionService` | Yes |
| `conversation_handoffs` | id | `tenant_id` | conversation_id, counsellor_id, status, is_current | (tenant_id,conversation,is_current) | counsellor restrict | `ConversationHandoff` | Yes |
| `ai_runs` | id | `tenant_id` | request_uuid, conversation_id, message_id?, provider, model, tokens?, status | (tenant_id,created_at) | message nullOnDelete | `AiRun` | Yes |

Lead qualification extras live in `leads.metadata` (`contact_asked_fields`, `counselling_asked_fields`, budget, NEET, timeline, geo, …).

### End-to-end visitor message trace

1. `POST` widget message → `routes/widget.php` → `WidgetGatewayController::sendMessage`
2. Session/origin → `ResolveWidgetSession` + `WidgetTenantResolver` (at session start)
3. `ConversationService::addVisitorMessage`
4. Idempotency → `AiIdempotencyCoordinator::resolveVisitorMessage`
5. Intent short-circuit → `ConversationalIntentHandler`
6. Usage reserve → `UsageTrackingService::reserve`
7. Lead extract → `ChatLeadExtractionService::processMessage`
8. Context / counselling / contact / inquiry helpers
9. Knowledge → `PublishedKnowledgeSearchService::searchPublished`
10. Prompt → `AiPromptBuilder::build` → `AiConversationOrchestrator::respond` → provider
11. Fallback enhance / static fallback → assistant `Message` storage
12. Asked-field bookkeeping + `HandoffPromotionService::evaluate`

---

## D. Exact local read-only commands executed

```
git rev-parse HEAD
# 314624b811afa18148e15dea43508658036c56df
git rev-parse HEAD^
# 02fbea64006bdd41eac78965cc1c6ed303effa76
git status --porcelain
D:\php83\php.exe -v
# PHP 8.3.31

# APP_ENV checks
# .env APP_ENV=local; phpunit.xml APP_ENV=testing + sqlite :memory:

# Isolated QA copy (not the app DB; not production host)
D:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -P 3310 -u root -e "CREATE DATABASE IF NOT EXISTS ai_counsellor_p4a_qa ..."
# import database/irmein_ai_counsellor-Live_bk-14-7-2026.sql → ai_counsellor_p4a_qa

# SELECT-only evidence (examples)
D:\xampp\mysql\bin\mysql.exe ... ai_counsellor_p4a_qa -e "SET SESSION TRANSACTION READ ONLY; ..."

# Search reproduction (read-only)
$env:APP_ENV='local'; $env:DB_DATABASE='ai_counsellor_p4a_qa'
D:\php83\php.exe storage\app\audits\p4a_search_probe.php

# Exporter (refuses without --read-only; refuses production)
D:\php83\php.exe artisan ai:knowledge-audit --tenant=06bc90df-21cc-4e19-b300-a3b5c5f6e667 --site=13 --from=2026-06-01 --to=2026-07-24 --export=storage/app/audits/p4a-irme --read-only
```

App `.env` still points at `ai_counsellor` (empty knowledge). QA runs used **process env override** `DB_DATABASE=ai_counsellor_p4a_qa` only — no committed config change.

---

## E. SQL safety proof

`database/qa/p4a_read_only_knowledge_lead_audit.sql`:

- `SET @var = …` session variables only (4).
- `SELECT` — remaining statements (inventory, duplicates, searchability, conversations, leads).
- PowerShell: `Select-String … '(insert|update|delete|replace|alter|create|drop|truncate|lock|call|grant)\b'` → **no matches**.
- Extra guard used: `SET SESSION TRANSACTION READ ONLY;`

Artisan `ai:knowledge-audit`: mandatory `--read-only`; refuses `production`; `DB::table` / `DB::select` only; local CSV/JSON; PII masked in aggregates; full bodies only with `--include-conversations`; forbidden column deny-list; no embedding vectors in schema.

---

## F. Counts and representative examples (local QA DB `ai_counsellor_p4a_qa`)

**Tenant:** IRME INSTITUTE `irme001` id **5**, uuid `06bc90df-21cc-4e19-b300-a3b5c5f6e667`, site id **13**.

| Metric | Value |
|---|---|
| Published FAQs | 96 (all searchable; 0 thin/empty; 0 duplicate titles) |
| `knowledge_fees` rows | 0 |
| `courses` rows | 0 |
| `documents` rows | 0 |
| Conversations (window) | 145 with activity in dump; 5510 total rows for tenant |
| Visitor messages | 182 |
| Assistant fallback bodies | 56 |
| Fallback conversations (export) | 33 |
| First-assistant-was-fallback | 21 |
| Short follow-up fallback w/ prior course mention | 16 |
| Leads | 38 |
| Lead has real name / mobile / email / location / course | 2 / 5 / 0 / 4 / 3 |

**Search probe (site 13):**

| Query | Hits |
|---|---|
| `Cms ed fee` | 5 (fee FAQs including 21,500 / 70,000) |
| Long CMS ED + admission + Kakinada (124 chars) | **0** (truncated + AND) |
| `Mujhe cch Krna h` | **0** |
| `Kya fee h` | **0** |
| `Fee, college place` | **0** |
| `Dhanbad mai ye course h kya` | **0** |
| `Dibrugarh hai` | **0** |
| `cch fee` / `CCH` | 5 (fee INR 10,900 present) |

**Present fee text (ids):** 37, 83 (CMS ED 21,500 / 70,000); 86 (CCH 10,900). Registration INR 199 in admission FAQ 43.

Exports under `storage/app/audits/p4a-irme/`: `knowledge-records.csv`, `knowledge-aliases.csv`, `knowledge-sources.csv`, `knowledge-quality-issues.csv`, `unanswered-questions.csv`, `fallback-conversations.csv`, `lead-capture-gaps.csv`, `audit-summary.json`. No `knowledge-chunks.jsonl` (no chunk tables).

---

## G. Production read-only command plan (NOT executed)

1. Read-only MySQL account or `SET SESSION TRANSACTION READ ONLY;`.
2. Run `database/qa/p4a_read_only_knowledge_lead_audit.sql` with `@tenant_id` = live IRME.
3. `php artisan ai:knowledge-audit --tenant=<uuid> --read-only --export=/tmp/p4a-prod --from=… --to=…` (add `--include-conversations` only with PII approval).
4. Compare unanswered questions to knowledge-records for missing vs present-but-not-retrieved.
5. No writes, cache clears, or config changes on production.

---

## H. Minimum P4B implementation plan (dependency order)

1. **Scoring retrieval (not AND-gating)** — weighted OR / coverage scoring; raise or remove 120-char truncation; language-neutral stop tokens (Roman-Hindi function words). Unblocks B/C/E/F/G.
2. **Conversation topic state** — persist active course/topic from tenant catalogue / published titles (data-driven); inject into short follow-ups. Unblocks D/G.
3. **Tenant-configurable alias map** — seed from `knowledge-aliases.csv` / title-discovered tokens; never hard-code IRME courses in engine.
4. **Graduated fallback** — first miss clarify; contact block from second miss or explicit request; fix `HandoffPromotionService` assistant-role detection.
5. **Lead capture on all reply paths** — ask name/mobile even on fallback; generalise counselling beyond MBBS; stop marking fields asked when not emitted.
6. **De-tenant engine defaults** — move IRME contact URLs/phones and course literals out of `config/widget.php` / helpers into tenant settings (see J).
7. Optional: FULLTEXT on `knowledge_versions(title, body)` after scoring can use it.

---

## I. Missing facts vs present-but-not-retrieved (IRME QA dump)

**Present but not retrieved (content exists; engine fails):**
- CMS ED fee 21,500 / 70,000 — found by `"Cms ed fee"`, missed by long multi-intent query (B).
- CCH fee 10,900 / eligibility / duration — found by `"CCH"` / `"cch fee"`, missed by `"Mujhe cch Krna h"` and follow-up `"Kya fee h"` (C/D).
- CMS ED admission / registration (FAQ 43) — same AND/truncation fragility for long combined questions.

**Missing from knowledge (no city/centre × course facts):**
- Kakinada college address (location FAQ 50 = Deoband + Jungpura only).
- Dhanbad / Dibrugarh availability or delivery-mode.
- Structured `knowledge_fees` / `courses` catalogue rows (0) — fees only in FAQ prose, invisible to any fee-table join (none exists in search).

---

## J. Hard-coding audit (engine must not bake IRME / cities / phones)

**P4A confirmation:** no P4B/engine change in this phase hard-codes IRME, CMS ED, CCH, cities, phones, or domains. The audit SQL resolves tenant by runtime filter; the artisan command takes `--tenant` / `--site`; alias export discovers tokens from **that tenant’s published titles** (no fixed course list).

**Existing engine leakage to remove in P4B (unchanged here):**

| Location | Hard-coded value |
|---|---|
| `config/widget.php` knowledge_fallback / inquiry defaults | `info@irme.in`, `+91-7037444888`, `https://irme.in/enquiry.php` |
| `WidgetKnowledgeFallbackHelper` defaults + `openingLineForKnowledge()` | IRME / CMS ED / BNYS / DNYS / Cupping literals |
| `WidgetContactCaptureHelper` | “IRME counsellor” wording |
| `ChatLeadExtractionService` | CMS ED / MBBS programme literals |
| `CounsellingFlowHelper::isMbbsAbroadEnquiry` | MBBS-abroad activation |

---

## Testing

- New: `tests/Feature/KnowledgeAuditCommandTest.php` — **7 passed** (71 assertions): refuses without `--read-only`; refuses production; tenant isolation / cross-tenant exclusion; zero DB writes; PII masking + forbidden columns; deterministic exports; conversation export gated.
- Existing suites run unchanged (APP_ENV=testing, sqlite `:memory:`):
  - Knowledge/widget/AI/idempotency/fallback: **96 passed** (440 assertions)
  - Site/prompt isolation + lead identity: **16 passed** (51 assertions)
- No expected behaviour of retrieval, fallback, or lead capture was modified.

## Scope confirmation

No retrieval, lead-capture, fallback, or UI behaviour changed. Deliverables: SQL script, `ai:knowledge-audit` command, safety tests, this report, local QA exports. **No production ZIP.**
