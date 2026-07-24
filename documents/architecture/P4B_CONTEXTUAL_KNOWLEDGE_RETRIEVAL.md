# P4B — Contextual Knowledge Retrieval

**Status:** Implementation complete (testing / tenant configuration phase)  
**Branch scope:** P4B contextual retrieval, aliases, conversation context, staged fallback, handoff counting  
**Deployment posture:** **No production deployment.** Engine behaviour is tenant-agnostic; institution facts, contacts, and course aliases must be supplied per tenant via configuration, published knowledge, and `knowledge_aliases` — never baked into platform code.

**Principal services:**

| Component | Path |
|-----------|------|
| Query understanding | `app/Services/Knowledge/QueryUnderstandingService.php` |
| Alias resolution | `app/Services/Knowledge/KnowledgeAliasResolver.php` |
| Conversation context | `app/Services/Knowledge/ConversationKnowledgeContextService.php` |
| Ranked retrieval | `app/Services/Knowledge/PublishedKnowledgeSearchService.php` |
| Evidence composition | `app/Services/Knowledge/KnowledgeEvidenceComposer.php` |
| Staged fallback | `app/Services/AI/WidgetKnowledgeFallbackHelper.php` |
| Contact resolution | `app/Services/Knowledge/TenantContactResolver.php` |
| Widget orchestration | `app/Services/Widget/ConversationService.php` |
| Handoff promotion | `app/Services/Widget/HandoffPromotionService.php` |
| Retrieval contract | `app/Contracts/Knowledge/KnowledgeRetrievalContract.php` |

**Configuration:** `config/knowledge.php`, `config/widget.php`

---

## 1. Root causes addressed (from P4A)

P4A (`documents/audits/P4A_AI_KNOWLEDGE_LEAD_AUDIT.md`) identified retrieval and fallback failures against a read-only IRME QA copy. P4B addresses each root cause without hard-coding tenant-specific courses, cities, fees, or contacts.

| P4A failure | Root cause | P4B fix |
|-------------|------------|---------|
| **A–B** Long multi-intent query misses fee FAQ that short query finds | AND-of-all-tokens LIKE gate; 120-char query truncation | OR-based candidate fetch; weighted scoring with coverage filter; `max_search_query_length` raised to **2000** (`config/knowledge.php`) |
| **C** `"Mujhe cch krna h"` → generic fallback | English-only stop words; Roman-Hindi wrappers treated as required tokens | `QueryUnderstandingService` strips Hinglish function words; alias map resolves abbreviations to canonical labels |
| **D** Follow-up `"Kya fee h"` ignores prior course | No conversation topic slot; follow-up still AND-gated | `conversations.metadata.knowledge_context` stores `active_entity`; contextual follow-up reuses entity for retrieval |
| **E** `"Fee, college place"` → contact dump on first miss | No multi-intent split; no clarify-first policy | Per-intent `searchForIntent`; staged fallback (`clarification_first`, `contact_after_failures`) |
| **F–G** Location queries without course context | No active-course state; city-only queries treated as full retrieval | Location decision table; `missing_course` clarification when city present but entity unknown |
| **H** Contact block on first retrieval miss; handoff dead | `HandoffPromotionService` counted `MessageRole::System` only; fallbacks stored as `Assistant` | Assistant metadata types counted; clarifications excluded from handoff threshold |
| **I** Fee FAQs not retrieved reliably | Fee ranking ad hoc; AND gate | Structured scoring boosts (`entity_*`, `intent_*`, numeric body boost); alias + entity token injection |
| **J** IRME hard-coding in engine | Baked emails, phones, URLs, course literals in config/helpers | Empty platform defaults; `TenantContactResolver` blocks legacy baked needles; programme interest via aliases |

---

## 2. Query normalisation

**Service:** `QueryUnderstandingService`

Normalisation runs on a **copy** of the visitor message for retrieval and understanding only. The stored visitor `messages.body` is never mutated.

### Pipeline

1. **Case and punctuation** — lowercase; `&` / `+` → space; strip non-letter/digit except spaces; collapse whitespace.
2. **Spelling corrections** — bounded typo map (e.g. `broucher` → `brochure`, `coure` → `course`, `eligibilty` → `eligibility`, `duraton` → `duration`, `doceuments` → `documents`).
3. **Tokenization** — split on spaces.
4. **Meaningful token extraction** — remove Hinglish wrappers and English stop words; **never** strip the sole remaining content token (preserves `"cch"`, city names).
5. **Language style** — `english`, `roman_hindi`, or `undetermined` based on Hinglish function-word density and message shape.
6. **Intent detection** — phrase and token matching against `INTENT_PHRASES` (fee, eligibility, duration, admission, documents, overview, location, centre, address, delivery_mode, online, exam, certification, intake).
7. **Location detection** — preposition patterns (`in`, `at`, `mai`, `mein`, `near`, `from`); city-before-preposition (`"Dhanbad mai …"`); bare place questions with place cues (`"Dibrugarh hai"`).

### Hinglish wrappers removed (non-exhaustive)

`mujhe`, `kya`, `krna`, `karna`, `hai`, `h`, `ye`, `mai`, `mein`, `ka`, `ki`, `ke`, `batao`, `chahiye`, `lena`, …

Roman-Hindi interest utterances therefore reduce to entity tokens (e.g. `"Mujhe cch krna h"` → meaningful token `cch`) before alias resolution expands to canonical labels.

---

## 3. Alias architecture

### Table: `knowledge_aliases`

Migration: `2026_07_24_150001_create_knowledge_aliases_table.php`

| Column | Purpose |
|--------|---------|
| `tenant_id` | Required tenant scope |
| `tenant_site_id` | Optional site-specific alias (nullable = tenant-global) |
| `knowledge_item_id` | Optional link to a published item |
| `canonical_label` | Canonical course / programme name used in retrieval |
| `alias` | Display alias as entered by tenant admin |
| `alias_normalized` | Normalised form for matching |
| `locale` | Optional locale hint |
| `status` | `active` or `disabled` |
| `priority` | Higher priority wins tie-breaks (default 100) |

Indexes: `(tenant_id, status, alias_normalized)`, `(tenant_id, tenant_site_id)`, `(tenant_id, tenant_site_id, alias_normalized)`.

### Normalisation (`KnowledgeAliasResolver::normalizeAlias`)

Lowercase; unify `-`, `_`, `/` to spaces; strip punctuation; collapse spaces; compact form removes spaces for dash/spacing variants (`cms-ed` ↔ `cms ed` ↔ `cmsed`).

### Resolution order

1. Load **active** aliases for `tenant_id` where `tenant_site_id` IS NULL **or** matches current site; order by `priority` DESC.
2. **Exact** normalised message match → confidence `1.0`.
3. **Contained phrase** match (word-boundary) → confidence `0.55–0.95` by alias length ratio.
4. **Compact normalised** match → confidence up to `0.95`.
5. **Finalize:** prefer longest alias at max confidence; if multiple **different** `canonical_label` values tie → status `ambiguous`.
6. Otherwise status `exact`, `alias`, or `normalised` with deduplicated hits.

### Isolation rules

- Queries always filter `tenant_id`; site filter is `(tenant_site_id IS NULL OR tenant_site_id = :site)`.
- **No cross-tenant** alias or context leakage (enforced in tests and `ConversationKnowledgeContextService::assertSameTenant`).
- Disabled aliases return status `none`.
- Duplicate `(tenant_id, tenant_site_id, alias_normalized, canonical_label)` rejected on create.

Tenant admins seed aliases from published titles or CSV import — the engine never ships a fixed course list.

---

## 4. Conversation context lifecycle

### Storage

Migration: `2026_07_24_150002_add_metadata_to_conversations_table.php` adds nullable JSON `conversations.metadata`.

Knowledge state lives under **`metadata.knowledge_context`** (`ConversationKnowledgeContextService::METADATA_KEY`).

### Fields

| Field | Type | Meaning |
|-------|------|---------|
| `active_entity` | string? | Last confidently resolved course / programme |
| `active_entity_knowledge_item_id` | int? | Optional linked knowledge item |
| `active_location` | string? | Last detected or stated location |
| `last_intent` | string? | Primary intent from last successful answer |
| `last_successful_topic` | string? | Title or topic label from last hit |
| `consecutive_retrieval_failures` | int | Staged-fallback counter (default 0) |
| `last_clarification_type` | string? | e.g. `course`, `location`, `unresolved_entity` |
| `updated_at` | ISO8601? | Last context write |

### Update rules (`ConversationService::syncKnowledgeContextAfterReply`)

| Event | Action |
|-------|--------|
| Successful answer with resolved entity + knowledge hits | `rememberSuccessfulEntity` — sets entity, optional location/intent/topic; **resets** `consecutive_retrieval_failures` to 0 |
| Clarification or empty-knowledge fallback / provider unavailable | `incrementFailure`; if clarification, `rememberClarification` |
| Partial answer with some knowledge | Reset failures when knowledge non-empty; may `rememberLocation` |
| Location-only update | `rememberLocation` without overwriting entity |

Context is read at the start of each retrieval via `searchWithUnderstanding(..., $conversation)` and passed into `QueryUnderstandingService::understand`.

### Contextual follow-up eligibility

Reuse `active_entity` when:

- Message is a **short contextual follow-up** (≤40 chars or ≤3 meaningful tokens, intent-only tokens), or
- Location follow-up with no new non-location substance (`shouldReuseContextForLocationFollowUp`).

---

## 5. Retrieval ranking formula

Configuration keys in `config/knowledge.php` → `retrieval`:

| Signal | Config key | Default | Application |
|--------|------------|---------|-------------|
| Entity in title | `entity_title_boost` | **100** | All entity tokens present in title |
| Entity in body | `entity_body_boost` | **60** | Entity tokens in body but not title |
| Intent in title | `intent_title_boost` | **50** | Any intent synonym in title |
| Intent in body | `intent_title_boost × 0.5` | **25** | Intent synonym in body only |
| Full normalised phrase | `phrase_boost` | **40** | Visitor normalised message substring match |
| Token in title | `token_title_boost` | **12** | Per matched coverage token |
| Token in body | `token_body_boost` | **5** | Per matched coverage token |
| Numeric token in body | — | **max(5, 40)** | INR amounts, IDs (e.g. `21500`) |
| Full coverage bonus | — | **+25** | When matched/coverage ≥ 0.99 |
| Minimum score | `min_score` | **35** | Rows below threshold discarded |
| Short-query bar | — | **min(35, 5)** | When ≤2 search tokens and no entity tokens |
| Token coverage floor | `min_token_coverage` | **0.34** | Applied to **meaningful + entity tokens only**; sub-threshold → score 0 when no entity tokens |
| Candidate pool | `candidate_limit` | **40** | SQL pre-filter size |

### Candidate fetch (not AND-gating)

`fetchCandidates` uses **OR** LIKE on any search token (length ≥ 2) against `knowledge_versions.title` and `body`. Weak rows are removed by score and coverage — not by requiring every query token in one row.

### Entity enforcement

When entity tokens exist (from alias resolution), rows must contain **all** entity tokens in title+body or they are excluded after scoring.

### Coverage tokens

`coverageTokens = unique(entityTokens ∪ meaningfulTokens)` (length ≥ 2). Intent synonym expansions contribute to search tokens and secondary half-weight hits but do **not** inflate the coverage denominator — preventing solid body matches from being zeroed when intent tokens are absent from the FAQ wording.

---

## 6. Multi-intent splitting

`PublishedKnowledgeSearchService::searchWithUnderstanding`:

1. Detect intents (default `overview` if none).
2. For **each intent**, call `searchForIntent($tenant, $understanding, $intent, $perIntentLimit, $siteId)`.
3. Build intent-specific token sets: entity tokens + intent synonyms + up to 8 meaningful tokens + location token for location-class intents.
4. **Merge** hits by knowledge item `uuid` (deduplicate across intents).
5. Sort merged set by `score` DESC; take top `$limit`.
6. Populate `by_intent` and `missing_intents` (intents with zero hits).

This allows a long query mentioning fee, admission, and location to retrieve separate FAQs per intent instead of failing AND-of-all-tokens.

---

## 7. Evidence combination

Evidence flows through three layers:

1. **Retrieval layer** — ranked items with `excerpt`, `matched_intent`, `score`.
2. **Deterministic composition** — `KnowledgeEvidenceComposer` for clarifications, partial answers, and location replies (never invents fees, cities, or institution names).
3. **Provider layer** — when deterministic paths do not apply, `AiPromptBuilder` receives knowledge excerpts; `WidgetKnowledgeFallbackHelper::toPromptBlock` instructs answer verified parts first.

`KnowledgeEvidenceComposer::composePartialAnswer` formats bullet lists per intent for verified excerpts and explicitly lists missing intent labels without contact channels.

Affirmation follow-ups (`"yes"`, `"ok, duration?"`) re-query topics extracted from the last assistant question (`searchMergedTopicQueries`).

---

## 8. Partial-answer policy

Triggered in `ConversationService::maybeDeterministicKnowledgeReply` when:

- `count(intents) > 1`
- At least one intent has hits (`$foundMap` non-empty)
- At least one intent is in `$missingIntents`

**Behaviour:**

- Return `partial_answer` metadata type.
- Include verified excerpts for found intents.
- State which topics lack verified in-chat details.
- **No** email / WhatsApp / enquiry-form block on partial answers.
- Offer a single follow-up question.
- **Does not** increment handoff fallback count (`countAsFailure = false`).

Unit-tested in `ContextualKnowledgeRetrievalTest::test_partial_answer_keeps_verified_parts_without_contact_block`.

---

## 9. Location decision table

Applied when `detectedLocation !== null`, `resolvedEntity !== null`, and location-class intents are present. Location hits are merged from `location`, `centre`, and `address` intents; delivery from `online` and `delivery_mode`.

| Condition | Case key | Reply behaviour |
|-----------|----------|-----------------|
| Location FAQ mentions the detected city/place | `verified_centre` | Confirm verified centre/location; optional delivery excerpt |
| No city mention but online/distance/hybrid delivery verified | `online_only` | No physical centre listing; cite verified online/remote study mode |
| Admission/registration online but study mode not online | `admission_online_not_study` | Distinguish admission channel from study delivery |
| Entity known, location asked, no matching centre or online delivery KB | `incomplete_inventory` | Honest gap — no invented branch |
| City/place detected, **no** active or resolved entity | `missing_course` | Ask which course/programme (clarification) |
| Delivery mode asked but no verified delivery KB | `delivery_unverified` | Gap message for delivery mode |

Bare place queries (`"Dibrugarh hai?"`) with `missingClarification = course` route to `missing_course` before provider invocation.

---

## 10. Delivery-mode distinctions

The engine separates three concepts that P4A conflated:

1. **Physical centre / campus / branch** — location intents + city token matching in retrieved excerpts.
2. **Study delivery** — online learning, distance, hybrid (`knowledgeMentionsOnlineDelivery`).
3. **Admission / registration channel** — apply online, online registration (`knowledgeMentionsOnlineAdmissionOnly`).

`admission_online_not_study` prevents implying online study when only online registration is documented.

Delivery notes in location replies pass through at most **280 characters** of verified excerpt — never generated prose.

---

## 11. Fallback stages

Configuration: `config/knowledge.php` → `fallback`:

| Key | Default | Meaning |
|-----|---------|---------|
| `clarification_first` | `true` | First empty-knowledge miss asks a clarification |
| `contact_after_failures` | **2** | Contact block only after this many consecutive retrieval failures |

### Stage flow

```
Visitor message
    → Retrieval (+ understanding)
    → Deterministic clarify / partial / location?  → return (may increment failure counter)
    → AI provider path
    → enhanceReplyIfNeeded / buildKnowledgeFallbackReply
```

| Stage | Trigger | Reply type | Contact details? |
|-------|---------|------------|------------------|
| **0 — Success** | Knowledge hits + provider or deterministic answer | `knowledge_answer` / `partial_answer` | No |
| **1 — Clarify** | Empty knowledge, `failureCount < threshold`, `clarification_first` | `clarification` | **No** |
| **2 — Contact fallback** | `failureCount ≥ threshold` or provider gap after clarify | `knowledge_fallback` | Only if tenant/config contacts resolved |
| **Provider failure** | AI transport/error (`providerFailed = true`) | `provider_unavailable` | Safe fallback; **skips** clarify-first staging |

Contacts resolve via `TenantContactResolver::forTenant` → env `WIDGET_KNOWLEDGE_FALLBACK_*` and optional widget settings columns. If no valid contacts, neutral clarify / counsellor-invite wording only.

---

## 12. Handoff counting fix

**Service:** `HandoffPromotionService`

### Counted toward repeated fallback

Assistant (or legacy System) messages where metadata `type` ∈:

- `knowledge_fallback`
- `provider_unavailable`
- `provider_fallback`

Plus legacy body heuristics when metadata absent.

### Explicitly **excluded** (do not count)

`counselling_continuity`, **`clarification`**, `partial_answer`, `knowledge_answer`, `handoff_offer`, `conversational_reply`, `contact_saved`

### Threshold

`max(2, config('knowledge.fallback.contact_after_failures', 2))` — promoting prominent handoff UI when repeated fallbacks or explicit human request.

**P4A bug:** counting only `MessageRole::System` while fallbacks were stored as `Assistant`. **P4B fix:** filter includes `Assistant`; metadata types drive classification.

Note: clarifications **increment** `consecutive_retrieval_failures` for staging but **do not** increment handoff fallback count.

---

## 13. Tenant-specific hard-coding removed

The following P4A leakage points were de-tenanted:

| Location | Change |
|----------|--------|
| `config/widget.php` → `knowledge_fallback` | Defaults empty; env `WIDGET_KNOWLEDGE_FALLBACK_*` per deployment |
| `WidgetKnowledgeFallbackHelper` | Contact via `TenantContactResolver`; no institution-specific opening lines |
| `TenantContactResolver` | Blocks legacy needles (`irme.in`, `info@irme`, `7037444888`, …) |
| `ChatLeadExtractionService::detectProgrammeInterest` | Uses `KnowledgeAliasResolver` first; generic MBBS token fallback only |
| `CounsellingFlowHelper` | No CMS ED / IRME course literals in retrieval path |
| `WidgetContactCaptureHelper` | Generic counsellor wording |
| `PublishedKnowledgeSearchService` | Scoring and intents are generic; no tenant course tables |
| `KnowledgeEvidenceComposer` | Templates only; entity/location passed as parameters |

**Rule:** No production deployment should rely on platform defaults for institution identity. All course names, fees, cities, and contacts must come from **tenant published knowledge**, **`knowledge_aliases`**, and **environment configuration**.

---

## 14. Tenant settings required before deployment

Before enabling widget AI for a tenant in production:

| Requirement | Source |
|-------------|--------|
| `WIDGET_KNOWLEDGE_FALLBACK_EMAIL` | Env / tenant widget settings |
| `WIDGET_KNOWLEDGE_FALLBACK_WHATSAPP` | Env / tenant widget settings |
| `WIDGET_KNOWLEDGE_FALLBACK_INQUIRY_URL` | Env / `WIDGET_INQUIRY_FORM_URL` / tenant settings |
| `WIDGET_KNOWLEDGE_FALLBACK_RESPONSE_TIME` | Optional (default `"2 hours"`) |
| `WIDGET_KNOWLEDGE_FALLBACK_ENABLED` | Optional (default `true`) |
| **Alias map** | `knowledge_aliases` rows for abbreviations and Roman-Hindi tokens |
| **Published FAQs** | Fee, admission, location, delivery-mode content per course |
| Migrations applied | `knowledge_aliases` table; `conversations.metadata` column |

Run migrations on a **non-production** database first. Validate with fixture tests and tenant-specific QA matrix below.

---

## 15. Tenant / site isolation

| Layer | Isolation mechanism |
|-------|---------------------|
| Knowledge items | `knowledge_items.tenant_id`; optional `tenant_site_id` |
| Retrieval | All queries filter `tenant_id`; site filter includes tenant-global (`tenant_site_id IS NULL`) + current site |
| Aliases | `tenant_id` + optional `tenant_site_id`; resolver never joins cross-tenant |
| Conversation context | `assertSameTenant` on every write; context does not cross conversations or tenants |
| Widget session | `WidgetSession` resolves tenant + site at session start |
| Contacts | `TenantContactResolver::forTenant($tenant)` |

Tests: `ContextualKnowledgeRetrievalTest::test_tenant_alias_isolation_and_disabled_alias`, `test_conversation_context_does_not_cross_tenants`, `KnowledgeTenantSiteIsolationTest`.

---

## 16. Database migrations

### `2026_07_24_150001_create_knowledge_aliases_table.php`

Creates `knowledge_aliases` with tenant scope, optional site and knowledge item FK, normalised alias index. Composite FK on nullable site omitted for SQLite/MySQL portability — enforced in application queries.

### `2026_07_24_150002_add_metadata_to_conversations_table.php`

Adds nullable JSON `metadata` to `conversations` after `close_reason` for `knowledge_context` and future conversation-scoped state.

**Apply order:** aliases first (references `knowledge_items`), then conversations metadata.

---

## 17. Privacy and logging

- Visitor message bodies are stored in `messages` as today; P4B does not add new PII tables.
- Query understanding operates on message text in memory; normalised forms are not persisted separately.
- `ConversationKnowledgeContextService` stores course labels and city names in conversation metadata (tenant-scoped JSON).
- AI failure logging (`ConversationService`) records `tenant_id`, `conversation_id`, `error_category`, flags — **not** full visitor message content in the warning path.
- Contact resolution rejects known baked institution defaults to avoid accidental leakage of legacy platform contacts into tenant replies.
- Audit exports (P4A `ai:knowledge-audit --read-only`) remain the pattern for offline analysis; P4B does not expand automated export surface.

Operators should configure tenant contacts via env/secrets management, not committed `.env` files.

---

## 18. Focused tests

### Primary suite

**`tests/Feature/Knowledge/ContextualKnowledgeRetrievalTest.php`** (P4B)

| Test | Coverage |
|------|----------|
| `test_greeting_still_uses_conversational_intent_without_knowledge_fallback` | Hi → conversational path, no contact dump |
| `test_exact_fee_query_retrieves_aliased_course_fee` | Alias + fee retrieval |
| `test_roman_hindi_course_interest_resolves_alias_without_contact_dump` | `"Mujhe cch krna h"` |
| `test_unknown_abbreviation_asks_for_full_course_name` | Unknown abbrev → clarify |
| `test_contextual_fee_follow_up_uses_active_course` | `"Kya fee hai?"` + context |
| `test_english_contextual_duration_follow_up` | English follow-up |
| `test_long_multi_intent_query_retrieves_available_facts` | >120 char multi-intent |
| `test_partial_answer_keeps_verified_parts_without_contact_block` | Partial composer |
| `test_location_with_active_course_online_only` | Location + online-only inventory |
| `test_location_without_active_course_asks_which_course` | `"Dibrugarh hai?"` |
| `test_first_retrieval_miss_is_clarification_not_contact_dump` | `"Fee, college place"` |
| `test_handoff_counts_assistant_fallback_metadata_not_normal_answers` | Handoff counting fix |
| `test_tenant_alias_isolation_and_disabled_alias` | Tenant alias isolation |
| `test_ambiguous_alias_triggers_clarification_status` | Ambiguous alias |
| `test_conversation_context_does_not_cross_tenants` | Context isolation |

### Related tests

| File | Relevance |
|------|-----------|
| `tests/Feature/Knowledge/RetrievalSmokeTest.php` | End-to-end alias + fee smoke |
| `tests/Feature/Knowledge/KnowledgeTenantSiteIsolationTest.php` | Site + tenant retrieval boundaries |
| `tests/Unit/WidgetKnowledgeFallbackHelperTest.php` | Staged fallback, no baked contacts |
| `tests/Feature/Widget/ConversationalIntentRoutingTest.php` | Greeting / thank-you routing |

Run focused suite:

```bash
APP_ENV=testing php artisan test tests/Feature/Knowledge/ContextualKnowledgeRetrievalTest.php
```

---

## 19. Full-suite results

Executed under `APP_ENV=testing` with disposable SQLite (`:memory:` / temp file). No production database.

| Suite | Result |
|-------|--------|
| Focused P4B (`ContextualKnowledgeRetrievalTest`, `RetrievalSmokeTest`) | Passed |
| Knowledge + widget conversational + provider failure + idempotency + isolation | **83** passed |
| Full application suite | **630** tests, **629** passed, **1** skipped |

Migration up/down verified on disposable SQLite for:

- `2026_07_24_150001_create_knowledge_aliases_table`
- `2026_07_24_150002_add_metadata_to_conversations_table`

---

## 20. Known limitations

- **LIKE-based retrieval** — no FULLTEXT or vector index; very large corpora may need P4C indexing.
- **Alias administration** — no tenant UI in P4B; aliases created via API/seeder/tests.
- **Location inventory** — cities not in published knowledge cannot be verified; replies honestly state gaps.
- **Language** — Roman-Hindi and English only; Devanagari script not normalised in this phase.
- **Affirmation topic reuse** — English patterns only for `"yes"` / `"ok"` follow-ups.
- **Lead capture generalisation** — alias-aware programme interest added; progressive counselling flows beyond MBBS remain partially scoped to P4C.
- **Structured fees table** — `knowledge_fees` still not joined; fees must exist in FAQ prose or future structured retrieval.
- **Provider dependency** — non-deterministic paths still require AI provider; clarify-first does not apply to provider transport failures.
- **Handoff body heuristics** — legacy messages without metadata still use substring heuristics.

---

## 21. Scope deferred to P4C and P4D

### P4C (data, admin, lead capture)

- Tenant admin UI for alias CRUD and bulk CSV import
- Generalised progressive counselling beyond MBBS-abroad-only gating
- Lead capture on all reply paths; asked-field bookkeeping aligned with emitted questions
- Structured fee / course catalogue integration with retrieval
- Optional FULLTEXT index on `knowledge_versions(title, body)`
- Devanagari / mixed-script normalisation
- Alias export/import tooling from published titles (`ai:knowledge-audit` extensions)

### P4D (production rollout)

- Production migration runbook and tenant onboarding checklist
- IRME (or first tenant) alias seed from published inventory
- Production env configuration for `WIDGET_KNOWLEDGE_FALLBACK_*`
- Live monitoring dashboards for retrieval miss rate and fallback ratio
- A/B validation against P4A baseline queries on production-like data

**P4B explicitly excludes production ZIP deployment and live configuration changes.**

---

## Manual QA matrix (fixture-only)

Fixture tenant publishes generic courses (**Alpha Care**, **CCH**, etc.) and aliases — **not** production IRME data. City names below are fixture placeholders matching test scenarios.

| Visitor message | Detected language | Resolved course / entity | Location | Intents | Answer type | Fallback count increased? | Handoff offered? |
|-----------------|-------------------|--------------------------|----------|---------|-------------|---------------------------|------------------|
| `Cms ed fee` | english | Alpha Care (alias `cms ed`) | — | fee | `knowledge_answer` | No | No |
| Long multi-intent CMS ED + fee + admission + Riverdale address | english | Alpha Care | Riverdale | fee, admission, location, centre, … | `partial_answer` | No | No |
| `Mujhe cch krna h` | roman_hindi | CCH (alias `cch`) | — | overview (→ fee FAQ via retrieval) | `knowledge_answer` | No | No |
| `Kya fee hai?` (after CCH context) | roman_hindi | CCH (from context) | — | fee | `knowledge_answer` | No | No |
| `Fee, college place` | english | unresolved | — | fee, centre | `clarification` | **Yes** (1st miss) | No |
| `Dhanbad mai ye course` / `Dhanbad mai available hai?` (with Alpha Care context) | roman_hindi | Alpha Care (context) | Dhanbad | location, online | `partial_answer` / location case | No | No |
| `Dibrugarh hai?` | roman_hindi / english | unresolved | Dibrugarh | location | `clarification` (`missing_course`) | **Yes** | No |
| `Hi` | english | — | — | (conversational) | `conversational_intent` | No | No |
| `Thank you` | english | — | — | (conversational) | `conversational_intent` | No | No |
| Unknown abbrev (`Mujhe xyz krna h`) | roman_hindi | unresolved (`xyz`) | — | — | `clarification` (`unresolved_entity`) | No* | No |
| Explicit human request (`talk to a counsellor`) | english | — | — | — | `handoff_offer` | No | **Yes** |

\*Unknown-abbrev clarification may increment failure counter when classified as empty-knowledge clarify path; it does **not** emit `knowledge_fallback` or offer handoff on first turn.

### QA preconditions

1. `RefreshDatabase` or seeded fixture tenant with published FAQs and aliases per `ContextualKnowledgeRetrievalTest`.
2. `WIDGET_KNOWLEDGE_FALLBACK_*` set to test values only in QA env — never rely on platform baked defaults.
3. Migrations `2026_07_24_150001` and `2026_07_24_150002` applied.

---

## Architecture diagram (message path)

```mermaid
flowchart TD
    A[Visitor message] --> B[ConversationalIntentHandler]
    B -->|greeting/thanks| C[conversational_intent]
    B -->|knowledge question| D[KnowledgeAliasResolver]
    D --> E[QueryUnderstandingService]
    E --> F[PublishedKnowledgeSearchService]
    F --> G{Deterministic path?}
    G -->|clarify/partial/location| H[KnowledgeEvidenceComposer]
    G -->|no| I[AI Provider]
    I --> J[WidgetKnowledgeFallbackHelper]
    H --> K[syncKnowledgeContext]
    J --> K
    K --> L[HandoffPromotionService]
```

---

## Document control

| Field | Value |
|-------|-------|
| Phase | P4B |
| Supersedes | P4A retrieval/fallback behaviour (audit reference only) |
| Production deployment | **Not authorised in this phase** |
| Tenant facts source | Published knowledge + `knowledge_aliases` + env config only |
