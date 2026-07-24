# P4C — Progressive Tenant-Safe Lead Qualification

**Status:** Implementation complete (testing / tenant configuration phase)  
**Branch scope:** P4C progressive lead qualification, deterministic extraction, answer-first one-field capture  
**Deployment posture:** **No production deployment.** Engine behaviour is tenant-agnostic; course names, cities, fees, and contact wording must come from tenant knowledge, aliases, and configuration — never baked into platform code.

**Principal services:**

| Component | Path |
|-----------|------|
| Progressive qualification | `app/Services/Leads/ProgressiveLeadQualificationService.php` |
| Mobile normalisation | `app/Services/Leads/LeadMobileNormalizer.php` |
| Name validation / extraction | `app/Services/Leads/LeadNameGuard.php` |
| Identity resolution | `app/Services/Leads/LeadIdentityResolver.php` |
| Metadata merge | `app/Services/Leads/LeadMetadataUpdateService.php` |
| Legacy chat extraction | `app/Services/Leads/ChatLeadExtractionService.php` |
| Contact capture wrapper | `app/Services/AI/WidgetContactCaptureHelper.php` |
| Widget orchestration | `app/Services/Widget/ConversationService.php` |
| P4B entity context | `app/Services/Knowledge/ConversationKnowledgeContextService.php` |
| P4B query understanding | `app/Services/Knowledge/QueryUnderstandingService.php` |

**Configuration:** `config/leads.php` → `progressive.*`

**Related documents:** `documents/audits/P4A_AI_KNOWLEDGE_LEAD_AUDIT.md`, `documents/architecture/P4B_CONTEXTUAL_KNOWLEDGE_RETRIEVAL.md`

---

## Design principles

1. **Answer-first** — every reply answers the visitor’s question (from knowledge, deterministic evidence, or safe fallback) before appending at most **one** qualification question.
2. **One field at a time** — never ask for name, mobile, and city in a single turn.
3. **Tenant-safe** — no IRME, CMS ED, CCH, Dhanbad, or other institution-specific literals in engine code; fixture names in tests only.
4. **Deterministic extraction** — regex and guard-based capture for name, mobile, email, residence, and timeline; P4B supplies entity and availability-location context.
5. **Emitted-only asked bookkeeping** — a field is marked “asked” only when the exact question text appears in the **persisted** assistant reply body.
6. **No schema migration** — state lives in `leads.metadata.progressive_qualification` and reuses `conversations.metadata` from P4B.

---

## 1. Existing lead-capture failures (from P4A)

P4A (`documents/audits/P4A_AI_KNOWLEDGE_LEAD_AUDIT.md`) audited IRME widget traffic and found lead rows without usable contact data. P4C addresses the lead-capture slice of that audit.

| P4A failure | Root cause | P4C fix |
|-------------|------------|---------|
| **Lead rows exist but fields empty** | `ChatLeadExtractionService::shouldEnsureLeadForEngagement()` creates placeholder leads; `LeadNameGuard::storedName()` falls back to `Visitor` | `ProgressiveLeadQualificationService` activates only on substantive signals; asks one field at a time after useful answers |
| **MBBS-abroad-only progressive counselling** | `CounsellingFlowHelper::isMbbsAbroadEnquiry()` gated qualification | P4C runs for **all** tenants when `progressive.enabled`; MBBS counselling remains a separate parallel flow, not a gate |
| **Questions not emitted on fallback paths** | `WidgetContactCaptureHelper` only injected prompt instructions; static fallbacks omitted the question while asked bookkeeping could still run | `applyToAssistantReply()` appends deterministic questions post-generation; `markAskedIfEmitted()` requires substring match in persisted body |
| **English-only name / location regex** | Legacy extraction patterns (`my name is`, `from`, `based in`) | `LeadNameGuard` adds Roman Hindi patterns (`mera naam`, `main … hoon`); residence patterns include Hinglish (`… se hoon`, `mera city … hai`) |
| **Fee/year digits captured as mobile** | Naive digit scraping | `LeadMobileNormalizer` rejects fee-like, year-like, and OTP-like spans; requires phone cues in fee/year context |
| **Availability city treated as residence** | Location from “course in X?” stored on `lead.location` | `location_provenance` distinguishes `visitor_declared_residence` vs `requested_service_location`; only residence-grade provenance counts as known `location` |
| **No progressive state / re-ask policy** | Ad hoc `contact_asked_fields` array | Structured `progressive_qualification.asked` with turn-based re-ask cooldown |
| **Weak names overwrite verified names** | No confidence / provenance merge | Field-level provenance with confidence; verified or admin names protected below 0.99 confidence |

P4B fixes retrieval, fallback staging, and entity aliases; P4C fixes **how and when** contact fields are collected once the visitor is engaged.

---

## 2. Activation policy

Qualification **does not** start on bare greetings (`Hi`, `Hello`). Activation is evaluated in `ProgressiveLeadQualificationService::shouldActivate()`.

### Activation triggers (first match wins after `isActivated`)

| Trigger | Config / source | Notes |
|---------|-----------------|-------|
| Already activated | `metadata.progressive_qualification.activated` | Sticky for conversation lead |
| Explicit human request | `activate_on_human_request` (default `true`) | `force_activate` / `human_request` options from `ConversationService` |
| Contact extracted this turn | — | Any of `full_name`, `mobile`, `email` in extracted bundle |
| P4B resolved entity | `$understanding->resolvedEntity` | Alias-aware programme interest |
| Substantive intents | fee, eligibility, admission, duration, documents, location, centre, overview, intake | From `KnowledgeQueryUnderstanding` |
| Knowledge answered | `activate_after_knowledge_answer` (default `true`) | `knowledge_answered` option when retrieval hits non-empty |
| Programme / service interest extracted | — | From P4B entity or conversation context |
| Engagement threshold | `activation_visitor_messages` (default **1**) + engagement regex | Requires fee/admission/course/counsellor keywords in message |

### Non-activation

- Pure conversational intents (`Hi`, `Thank you`) — no lead, no question (`ProgressiveLeadQualificationTest::test_greeting_does_not_trigger_qualification_question`).
- Progressive disabled per tenant or globally — returns inactive skeleton.
- Clarification-only replies — qualification question suppressed via `skip_question_on_reply_types`.

### Tenant override

`tenant.settings.metadata.progressive_qualification.enabled` overrides `config('leads.progressive.enabled')`.

---

## 3. Qualification state machine

State is stored under `leads.metadata.progressive_qualification` (`ProgressiveLeadQualificationService::META_KEY`).

```mermaid
stateDiagram-v2
    [*] --> Inactive: conversation starts
    Inactive --> Activated: shouldActivate()
    Activated --> Asking: selectNextField() returns field
    Asking --> Activated: markAskedIfEmitted()
    Activated --> ContactReady: isContactReady()
    ContactReady --> ContactReady: optional fields may still be collected
    Asking --> Asking: visitor answers field → knownFields updated
    Asking --> Asking: reask_after_visitor_turns elapsed
    Asking --> Activated: field declined (future) / all missing skipped
```

### Metadata shape

| Key | Type | Meaning |
|-----|------|---------|
| `activated` | bool | Qualification flow has started |
| `activated_at` | ISO8601 | First activation timestamp |
| `contact_ready` | bool | All `contact_ready_fields` satisfied |
| `contact_ready_at` | ISO8601 | When contact-ready was first marked |
| `last_asked_field` | string | Last field key asked |
| `asked` | object | Per-field ask ledger (see §12) |
| `fields` | object | Per-field provenance ledger (confidence, source_type, captured_at) |

### Side effects on contact-ready

When `isContactReady()` becomes true:

- Sets `contact_ready` / `contact_ready_at`
- Promotes `qualification_status` from `null` or `NotReviewed` → `Potential` (`LeadQualificationStatus::Potential`)

### Per-turn pipeline (`processTurn`)

1. Extract fields from visitor message (+ P4B understanding).
2. Resolve or create lead (`resolveLead`).
3. Merge extraction into lead with provenance (`mergeIntoLead`).
4. Record invalid mobile attempts if applicable.
5. Evaluate activation; `markActivated` if newly active.
6. Select next field; build deterministic question (English or Roman Hindi).
7. Override to mobile correction prompt if invalid mobile detected.
8. Mark contact-ready when threshold met.

Return bundle includes `active`, `next_field`, `next_question`, `lead`, `known_fields`, `missing_fields`, `contact_ready`, `invalid_mobile`.

---

## 4. Default field order

Platform default order (`config/leads.php`):

```
full_name → mobile → location → interested_entity → preferred_contact_time → email → start_timeline
```

### Field keys and lead columns

| Field key | Lead column / metadata | Required by default |
|-----------|------------------------|---------------------|
| `full_name` | `leads.full_name` | Yes |
| `mobile` | `leads.mobile` | Yes |
| `location` | `leads.location`, `metadata.city_state` | Optional |
| `interested_entity` | `programme_interest`, `service_interest` | Optional |
| `preferred_contact_time` | `metadata.preferred_contact_time` | Optional |
| `email` | `leads.email` | Optional |
| `start_timeline` | `metadata.timeline` | Optional |

### Selection algorithm (`selectNextField`)

Walk `field_order` in order; skip fields that are:

- Already in `known_fields`
- Disabled for tenant (`fieldEnabled`)
- Marked `declined` in `asked[field].declined`
- Recently asked without enough visitor turns (`reask_after_visitor_turns`, default **2**)

Return the **first** eligible missing field — enforces one-at-a-time questioning.

---

## 5. Tenant / site configuration (`config/leads.php` → `progressive.*`)

Platform defaults only. Tenants may override via `tenant.settings.metadata.progressive_qualification`.

### Environment variables

| Env key | Config key | Default |
|---------|------------|---------|
| `LEAD_PROGRESSIVE_ENABLED` | `enabled` | `true` |
| `LEAD_PROGRESSIVE_ACTIVATION_MESSAGES` | `activation_visitor_messages` | `1` |
| `LEAD_PROGRESSIVE_REASK_TURNS` | `reask_after_visitor_turns` | `2` |
| `LEAD_PROGRESSIVE_AFTER_KNOWLEDGE` | `activate_after_knowledge_answer` | `true` |
| `LEAD_PROGRESSIVE_ON_HUMAN` | `activate_on_human_request` | `true` |
| `LEAD_PROGRESSIVE_EMAIL_REQUIRED` | `email_required` | `false` |
| `LEAD_PROGRESSIVE_PREFERRED_TIME_REQUIRED` | `preferred_contact_time_required` | `false` |
| `LEAD_PROGRESSIVE_LOCATION_REQUIRED` | `location_required` | `false` |
| `LEAD_PROGRESSIVE_ENTITY_REQUIRED` | `interested_entity_required` | `false` |
| `LEAD_PROGRESSIVE_TIMELINE_REQUIRED` | `start_timeline_required` | `false` |

### Config arrays

| Key | Purpose |
|-----|---------|
| `field_order` | Default qualification sequence |
| `required_fields` | Always askable: `full_name`, `mobile` |
| `optional_fields` | Askable when enabled: location, entity, time, email, timeline |
| `contact_ready_fields` | Minimum set for `contact_ready` (default: name + mobile) |
| `skip_question_on_reply_types` | Do not append PII questions: `clarification`, `conversational_intent`, `provider_unavailable` |

### Tenant settings metadata overrides

```json
{
  "progressive_qualification": {
    "enabled": true,
    "field_order": ["full_name", "mobile", "location"],
    "contact_ready_fields": ["full_name", "mobile"],
    "email_required": false,
    "location_required": true,
    "interested_entity_required": false,
    "preferred_contact_time_required": false,
    "start_timeline_required": false
  }
}
```

Site-specific progressive overrides are not yet split from tenant settings; `tenant_site_id` on leads preserves site provenance at creation time via existing lead services.

---

## 6. Deterministic extraction

All extraction runs in `ProgressiveLeadQualificationService::extractFields()` on the raw visitor message. P4B understanding is passed in but never mutates stored message bodies.

| Signal | Method | Output keys |
|--------|--------|-------------|
| Name | `LeadNameGuard::extractFromMessage` | `full_name` |
| Mobile | `LeadMobileNormalizer::extractFromMessage` | `mobile` or `rejected.mobile` |
| Email | Regex + `LeadIdentityResolver::normalizeEmail` | `email` |
| Residence | `extractExplicitResidence` patterns | `location`, `metadata.city_state`, `location_provenance=visitor_declared_residence` |
| Service location (availability) | `$understanding->detectedLocation` without residence | `metadata.requested_service_location` only — **not** `lead.location` |
| Entity interest | P4B `resolvedEntity` or `ConversationKnowledgeContextService` | `programme_interest`, `service_interest` |
| Preferred time | Regex on time phrases | `metadata.preferred_contact_time` |
| Start timeline | Regex on year/intake/urgency | `metadata.timeline` |
| Human request | Counsellor phrase regex | `requested_human_contact` |

Each captured scalar writes `metadata.field_provenance[field]` with `extraction_method`, `confidence`, `source_type`, and optional extras (e.g. masked mobile).

### Multi-field single message

When a visitor supplies name, mobile, and city in one message, all are extracted and merged; the next question targets the **first still-missing** field in order (`test_multiple_fields_one_message_same_lead`).

---

## 7. Name validation (`LeadNameGuard` — English + Roman Hindi)

**Service:** `app/Services/Leads/LeadNameGuard.php`

### Extraction patterns

**English:** `my name is`, `name is`, `this is`, `i am` (with stop before `and mobile/phone/email`, `from`, punctuation).

**Roman Hindi / Hinglish:** `mera naam …`, `naam … hai`, `main/mein … hoon/hun/hu`, `… naam hai`.

**Short reply:** 2–3 word name-only message matching Unicode letter pattern (e.g. `Rahul Sharma`).

### Validation rules (`isValidPersonName`)

- Length 1–50 characters; max 5 words
- No digits
- Unicode letters with spaces, apostrophe, hyphen, period
- Rejects `WEAK_KEYWORDS` (fee, course, counsellor, mobile, …) and `PLACEHOLDER_NAMES` (unknown, visitor, …)

### Storage semantics

- `storedName()` returns validated name or **`Visitor`** placeholder when invalid (legacy NOT NULL constraint).
- `isWeakLeadName()` — used by `knownFields()` to treat placeholder names as **unknown** for qualification.
- `shouldReplaceExistingName()` — incoming valid name replaces only weak existing names (`LeadMetadataUpdateService`).

### Provenance confidence

Name extraction stored at confidence **0.92**, marked `verified` when ≥ **0.9**.

---

## 8. Mobile normalisation (`LeadMobileNormalizer`)

**Service:** `app/Services/Leads/LeadMobileNormalizer.php`

### Pipeline

1. Reject empty messages.
2. In fee/year/OTP context without explicit phone cue → do not scrape digits.
3. Collect digit candidates via formatted-phone regex and compact `6–9` + 9 digits pattern.
4. Skip fee-like (near fee keywords), year-like (`19xx`/`20xx`), OTP-like (4–6 digits).
5. Normalise via `LeadIdentityResolver::normalizeMobile` → canonical 10-digit Indian mobile (`^[6-9]\d{9}$`).
6. International: E.164 `+digits` when explicit cue or leading `+` and 10–15 digits.

### Rejection / correction

- Explicit phone cue + invalid digits → `rejection: invalid_format`, `valid: false`
- Triggers soft correction question via `invalidMobileQuestion()` (English / Roman Hindi)

### Masking (`mask`)

Shows last 4 digits: `*******3210` — used in provenance metadata, not in visitor-facing replies.

### Test evidence

- `+91 98765-43210` → `9876543210`
- `Fee is 21500`, `admission in 2026`, `OTP is 123456` → no canonical mobile

---

## 9. Email validation

Email extraction uses a conservative inline regex on the visitor message, then:

```php
LeadIdentityResolver::normalizeEmail($match)
```

Rules:

- Lowercase trim
- `filter_var(..., FILTER_VALIDATE_EMAIL)`
- Stored only when blank on lead (`LeadMetadataUpdateService` — no overwrite of existing email)

Email questions append `(optional)` in Roman Hindi / English when asked; default config does **not** require email for contact-ready.

---

## 10. Location provenance (`visitor_declared_residence` vs `requested_service_location`)

Two distinct location concepts prevent polluting CRM residence with availability queries.

| Provenance | Set when | Written to `lead.location`? | Counts as known `location` field? |
|------------|----------|-------------------------------|-------------------------------------|
| `visitor_declared_residence` | Explicit residence patterns (`I am from X`, `Main X se hoon`, `mera city X hai`, …) | **Yes** | **Yes** |
| `requested_service_location` | P4B `detectedLocation` from availability question (`X mai ye course hai?`) | **No** — metadata only | **No** |
| `browser_geolocation` | Widget geo chip (legacy path) | Yes (when consented) | Yes |
| `p4b_location_context` | Provenance on metadata field | No | No |

`knownFields()` explicitly excludes location when `location_provenance === 'requested_service_location'` even if `city_state` metadata exists.

---

## 11. P4B entity-context integration

P4C consumes P4B outputs without duplicating alias resolution logic.

| P4B source | P4C use |
|------------|---------|
| `KnowledgeQueryUnderstanding.resolvedEntity` | Sets `programme_interest` / `service_interest` when not ambiguous; activates qualification |
| `KnowledgeQueryUnderstanding.detectedLocation` | `requested_service_location` metadata only |
| `KnowledgeQueryUnderstanding.languageStyle` | Question wording (`english` vs `roman_hindi`) |
| `KnowledgeQueryUnderstanding.intents` | Substantive-intent activation |
| `ConversationKnowledgeContextService.active_entity` | Fallback entity when understanding did not resolve but conversation context exists |

Entity provenance: `p4b_entity_context` or `conversation_context` with confidence from P4B entity confidence (min 0.7) or 0.75 from context.

Activation also fires when P4B answers knowledge (`knowledge_answered` option) if `activate_after_knowledge_answer` is true — typical path: fee FAQ answered → ask name.

---

## 12. Asked-field lifecycle (mark only when question emitted in persisted reply)

### Append phase (`applyToAssistantReply`)

- Takes generated reply body, reply type, and assessment bundle.
- Skips when reply type ∈ `skip_question_on_reply_types`.
- Skips duplicate if normalized body already contains normalized question.
- Appends `\n\n{question}` — question is **last lines** of reply.

### Mark phase (`markAskedIfEmitted`)

Called by `ConversationService` **after** message persistence with the **final** body string.

Conditions **all** required:

1. Lead exists
2. `next_field` and `next_question` non-empty
3. `replyContainsQuestion($persistedBody, $question)` — case-insensitive whitespace-normalized substring match

Updates `asked[field]`:

| Sub-key | Value |
|---------|-------|
| `ask_count` | Incremented |
| `last_asked_at` | ISO8601 now |
| `last_asked_turn` | Current visitor message count |
| `question` | Exact question text |
| `assistant_message_id` | Persisted assistant message |
| `answered` | `false` until field enters `known_fields` (future explicit flag) |

Also mirrors to legacy `metadata.contact_asked_fields` (`contact_name`, `contact_mobile`, `contact_city_state`).

### Invalid mobile ledger

`recordInvalidAttempt` sets `asked.mobile.invalid`, `last_invalid_at`, `last_invalid_message_id` without incrementing ask_count prematurely.

---

## 13. Answer-first response composition

Orchestration in `ConversationService::addVisitorMessage`:

```
Visitor message
  → ChatLeadExtractionService (legacy parallel path)
  → processTurn (P4C assessment)
  → Knowledge retrieval / deterministic / AI provider
  → applyToAssistantReply (append ≤1 question)
  → Persist assistant Message
  → markAskedIfEmitted
```

### Rules

1. **Knowledge answer precedes question** — fee/entity content appears before `\n\n` qualification line (`test_useful_fee_answer_asks_only_for_name`).
2. **One field** — never multiple contact prompts (`WidgetContactCaptureHelper::toPromptBlock` instructs provider the same).
3. **Clarification exception** — course/abbreviation clarifications must not append name/mobile (`test_clarification_does_not_append_personal_question`).
4. **Deterministic paths** — `finishDeterministicReply` and partial answers may append progressive question; clarifications and `provider_unavailable` may not.
5. **Human handoff path** — explicit counsellor request returns handoff offer first, then optional qualification question (`test_human_request_starts_capture_without_callback_claim`).
6. **Counselling flow precedence** — when `CounsellingFlowHelper` is active (MBBS abroad parallel track), P4C contact assessment is bypassed for that turn.

Language style: from P4B understanding when available; else `inferLanguageStyle()` on visitor message (Hinglish token hits ≥ 2 → `roman_hindi`).

---

## 14. Handoff integration

P4C cooperates with `HandoffPromotionService` without claiming false callbacks.

| Scenario | Behaviour |
|----------|-----------|
| Explicit human request (`isExplicitHumanRequest`) | Usage reservation released; static handoff offer message; progressive question appended if next field exists; `markAskedIfEmitted` on persisted reply |
| Repeated AI fallbacks (P4B) | Handoff prominence evaluated separately; P4C may still collect contact on successful knowledge paths |
| `handoff_offer` reply type | Not in `skip_question_on_reply_types` — contact question may follow offer |

Human request also sets `extracted.requested_human_contact` and activates via `activate_on_human_request`.

**No false promises:** replies must not claim “callback scheduled” or “counsellor has accepted” (`test_human_request_starts_capture_without_callback_claim`).

---

## 15. Lead reuse

Priority in `resolveLead()`:

1. **Conversation-linked lead** — `conversation.lead` always wins for same conversation.
2. **Identity match** — `LeadIdentityResolver::resolve` by normalised mobile, then email, scoped to `tenant_id`.
3. **Link conversation** — `identity->linkConversation()` when matched lead differs; transfers missing contact details from previous conversation lead.
4. **Create** — `LeadCreationService` with `LeadSource::WidgetConversation`, `sourceReference: chat:{uuid}`.

Same conversation never creates a second lead when identity merges (`test_same_conversation_reuses_one_lead`).

`ChatLeadExtractionService::processMessage` still runs before P4C for backward compatibility; P4C re-processes extraction with richer P4B context on the same turn.

---

## 16. Duplicate handling

| Duplicate type | Handling |
|----------------|----------|
| Same conversation, multiple turns | Single lead row; fields merged via `mergeIntoLead` |
| Same mobile, different conversation | `LeadIdentityResolver::findByMobile` links existing lead to new conversation |
| Same email, different conversation | `findByEmail` link path |
| Concurrent create race | `resolveLead` try/catch refreshes conversation lead on failure |
| Idempotent HTTP retry | See §18 — no duplicate visitor messages or ask counts |

Duplicate **leads** with same mobile within tenant are prevented by identity resolution before create; existing duplicate rows in legacy data are out of scope for automatic merge.

---

## 17. Conflict handling (same phone, different verified names)

In `resolveLead()`, when mobile matches an existing lead:

```
IF matched.full_name is filled AND NOT weak
   AND extracted.full_name differs (case-insensitive)
   AND matched.conversation_id is set AND ≠ current conversation
THEN do NOT auto-link — create new lead path instead
```

Rationale: prevent cross-visitor identity collision when two people share a typo-prone number or family phone.

Verified name protection on merge:

- `mergeIntoLead` skips provenance overwrite when existing field is `verified` or `admin_update` and incoming confidence < **0.99**
- Higher-confidence existing provenance wins over lower incoming
- `LeadMetadataUpdateService` + `shouldReplaceExistingName` blocks weak overwrites (`test_verified_name_not_overwritten_by_weak_candidate`)

---

## 18. Idempotency

Widget clients may send `request_id` (UUID) on `POST /widget/v1/messages`.

**Coordinator:** `AiIdempotencyCoordinator::resolveVisitorMessage`

- Same `request_uuid` → returns existing visitor message + successful assistant replay without re-running pipeline side effects.
- Replay path returns cached reply; progressive ask counts must not increment (`test_idempotent_retry_does_not_duplicate_ask_count`).

**AI runs:** `claimRun` / `finalizeSuccess` deduplicate by `request_uuid` and `triggering_message_id`.

**Asked-field safety:** `markAskedIfEmitted` only runs on fresh pipeline completions, not on idempotent replays (replay returns before `processTurn` side effects re-execute).

---

## 19. Privacy and logging (mask mobiles)

| Surface | Policy |
|---------|--------|
| Provenance metadata | Stores `masked` mobile via `LeadMobileNormalizer::mask()` alongside display raw in field provenance |
| Visitor replies | Full mobile may appear in assistant acknowledgement when visitor supplied it — not logged in this service |
| Application logs | `ConversationService` logs widget AI failures with `error_category`, not mobile numbers |
| Audit exports | Follow P4A `ai:knowledge-audit` masking conventions for aggregates |

Never persist full mobile in `progressive_qualification.fields.mobile.masked` — only last-4 pattern.

---

## 20. Tenant / site isolation

| Layer | Enforcement |
|-------|-------------|
| Lead queries | `tenant_id` on all `Lead` / `LeadIdentityResolver` lookups (`withoutGlobalScopes` + explicit tenant filter) |
| Widget session | Token resolves tenant + site before `ConversationService` |
| Identity match | Mobile/email resolve within single tenant only (`test_tenant_isolation_for_lead_updates`) |
| P4B context | `ConversationKnowledgeContextService::assertSameTenant` |
| Configuration | Platform defaults in `config/leads.php`; per-tenant overrides in settings metadata |

No cross-tenant lead linking or qualification state reads.

---

## 21. Schema changes (none required)

P4C uses existing JSON metadata columns:

| Storage | Key | Content |
|---------|-----|---------|
| `leads.metadata` | `progressive_qualification` | Activation, asked ledger, field provenance, contact_ready |
| `leads.metadata` | `location_provenance`, `requested_service_location`, `city_state`, … | Location semantics |
| `leads.metadata` | `contact_asked_fields` | Legacy mirror for helpers |
| `conversations.metadata` | `knowledge_context` | P4B active entity / location (read-only for P4C) |

No new migrations. Aligns with ADR-004 deterministic qualification in metadata.

---

## 22. Focused test evidence (`ProgressiveLeadQualificationTest`)

**Path:** `tests/Feature/Leads/ProgressiveLeadQualificationTest.php`

| Test | Asserts |
|------|---------|
| `test_greeting_does_not_trigger_qualification_question` | No name/mobile prompt; zero leads |
| `test_useful_fee_answer_asks_only_for_name` | Fee content first; name asked; not mobile; `last_asked_field=full_name` |
| `test_english_name_capture_then_asks_mobile` | Name stored; mobile question next |
| `test_roman_hindi_name_capture` | `Mera naam Rahul hai` → `Rahul` |
| `test_valid_indian_mobile_normalised` | Normaliser unit behaviour |
| `test_fee_and_year_not_treated_as_mobile` | Fee/year/OTP rejected |
| `test_multiple_fields_one_message_same_lead` | Single lead; name+mobile+location merged |
| `test_p4b_course_context_saved_as_interest` | Alias-resolved entity on lead |
| `test_location_availability_not_auto_residence` | Availability ≠ residence |
| `test_explicit_residence_saved` | `Main Riverdale se hoon` → residence provenance |
| `test_same_conversation_reuses_one_lead` | One lead row across turns |
| `test_verified_name_not_overwritten_by_weak_candidate` | Admin/verified name kept |
| `test_clarification_does_not_append_personal_question` | Unresolved abbrev → no PII question |
| `test_human_request_starts_capture_without_callback_claim` | Handoff wording safe |
| `test_tenant_isolation_for_lead_updates` | Two tenants → two leads |
| `test_idempotent_retry_does_not_duplicate_ask_count` | Same `request_id` → stable ask_count |
| `test_optional_email_not_required_for_contact_ready` | Name+mobile → `contact_ready` |
| `test_roman_hindi_qualification_wording` | Hinglish question variant |

Fixture data uses generic **Alpha Care**, **Beta Health**, **Riverdale** — not production IRME strings in engine code.

---

## 23. Full-suite result

Executed under `APP_ENV=testing` with disposable SQLite. No production database.

| Suite | Result |
|-------|--------|
| `ProgressiveLeadQualificationTest` | Passed |
| P4B + provider + idempotency + lead identity + conversational intents | Passed |
| Full application suite | See final P4C commit report |

No new P4C migrations. P4B migrations verified on disposable SQLite. Local MySQL was unavailable for optional dual-engine verification in this environment.

---

## 24. Manual QA matrix (fixture-only cases from brief)

Fixture tenant publishes generic courses (**Alpha Care**, **Beta Health**) and aliases — **not** production IRME data. City names are fixture placeholders.

| # | Steps / visitor input | Expected answer-first behaviour | Expected lead state | Expected next question |
|---|----------------------|---------------------------------|---------------------|------------------------|
| 1 | `Hi` | Conversational greeting only | No lead | None |
| 2 | `Cms ed fee` (alias → Alpha Care) | Fee FAQ content first | Lead created; entity interest | Name only (not mobile) |
| 3 | Turn 2: `My name is Rahul Sharma` | Acknowledgement + mobile ask | `full_name` set | Mobile |
| 4 | Turn 3: `My mobile is 9876543210` | Acknowledgement | `mobile` normalised | Location or next missing optional |
| 5 | `Mujhe cch karna hai` → `Mera naam Rahul hai` | Roman Hindi fee/interest path | `full_name=Rahul` | Mobile (Hinglish wording) |
| 6 | Single message: name + mobile + `I am from Riverdale` | One reply | All three fields merged | Next optional field only |
| 7 | `Alpha Care fee` → `Main Riverdale se hoon` | Answer then city ask if needed | `location=Riverdale`, provenance `visitor_declared_residence` | — |
| 8 | `Alpha Care details` → `Riverdale mai ye course hai?` | Knowledge/location reply | `requested_service_location` maybe set; **not** residence | Location question still allowed if residence unknown |
| 9 | `Mujhe xyz krna h` | Clarification (course) | No premature PII ask | None on clarification turn |
| 10 | `I want to talk to a counsellor` | Handoff offer; no false callback | Activation; capture may start | Name or mobile appended |
| 11 | Retry same message with same `request_id` | Identical reply | Unchanged ask_count | — |
| 12 | Tenant A vs Tenant B same script | Isolated replies | Separate leads per tenant | — |

### QA preconditions

1. `APP_ENV=testing` or seeded fixture tenant per `ProgressiveLeadQualificationTest`.
2. `LEAD_PROGRESSIVE_ENABLED=true` (default).
3. P4B migrations applied (`knowledge_aliases`, `conversations.metadata`).
4. Published FAQs + aliases for fixture courses only.

---

## 25. Known limitations

- **Legacy dual extraction** — `ChatLeadExtractionService` and P4C both run; eventual consolidation deferred.
- **MBBS counselling parallel track** — `CounsellingFlowHelper` still owns MBBS-abroad-specific prompts when active; can bypass P4C for that turn.
- **Declined fields** — `asked[field].declined` is honoured in selection but not yet set by visitor NLP (“prefer not to say”).
- **Email / timeline optional capture** — asked only when in enabled optional/required set; no format validation beyond normalise.
- **Single active question** — provider could theoretically ask contact question in body **and** receive append; dedupe via `replyContainsQuestion` prevents double identical text, not paraphrase.
- **International mobiles** — stored as E.164 when detected; Indian 10-digit is primary path.
- **Devanagari script** — Roman Hindi only; Devanagari name/location patterns deferred (P4D).
- **Admin UI** — no tenant admin screen for progressive settings; metadata JSON manual.
- **Structured fees / catalogue** — entity interest from aliases/context only; `knowledge_fees` table not joined.
- **Production deploy** — no migration runbook, monitoring, or IRME seed in this phase.

---

## 26. P4D items deferred

Production rollout and operational tooling remain out of scope for P4C code delivery:

| Item | Notes |
|------|-------|
| Production migration runbook | Deploy `config/leads.php` env defaults per environment |
| Tenant onboarding checklist | Progressive settings, alias seed, contact-ready policy |
| IRME / first-tenant alias seed | From published inventory — data task, not engine |
| Admin UI for progressive qualification | Field order, required flags, enable/disable |
| Alias CRUD / CSV import UI | Listed under P4B §21; still deferred |
| Devanagari / mixed-script normalisation | Name and city extraction |
| FULLTEXT on `knowledge_versions` | Retrieval performance |
| Live monitoring | Retrieval miss rate, qualification funnel, contact-ready conversion |
| A/B validation vs P4A baseline | Production-like data |
| Consolidate `ChatLeadExtractionService` with P4C | Reduce duplicate extraction |
| Visitor “decline to answer” handling | Set `asked[field].declined` |
| Site-level progressive overrides | `tenant_site_id` settings split |
| WhatsApp / omnichannel qualification | ADR-008 boundary |

**P4C explicitly excludes production ZIP deployment and live configuration changes.**

---

## Architecture diagram (qualification path)

```mermaid
flowchart TD
    A[Visitor message] --> B[AiIdempotencyCoordinator]
    B -->|replay| Z[Return cached reply]
    B -->|new| C[ChatLeadExtractionService]
    C --> D[ProgressiveLeadQualificationService.processTurn]
    D --> E[Knowledge / AI / Deterministic reply]
    E --> F[applyToAssistantReply]
    F --> G[Persist assistant Message]
    G --> H[markAskedIfEmitted]
    D --> I[(leads.metadata.progressive_qualification)]
    D --> J[P4B understanding + context]
    J --> D
```

---

## Document control

| Version | Date | Author | Notes |
|---------|------|--------|-------|
| 1.0 | 2026-07-24 | P4C implementation | Initial architecture — sections 1–26 |
