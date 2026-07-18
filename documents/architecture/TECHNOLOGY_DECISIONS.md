# Technology Decisions

**Last updated:** 2026-06-15 (Module 8 — complete)

## Principal reference

See [AI_COUNSELLOR_MASTER_ARCHITECTURE.docx](AI_COUNSELLOR_MASTER_ARCHITECTURE.docx) for full stack rationale.

---

## Current runtime (Phase 0B complete)

| Component | Version | Path / notes |
|-----------|---------|--------------|
| PHP | **8.3.31** | `D:\php83\php.exe` — project CLI only |
| XAMPP PHP | 8.0.30 (unchanged) | `D:\xampp\php\php.exe` — other projects only; **do not use for this project** |
| Laravel | **13.15.0** (skeleton 13.8.0) | Clean install via `create-project` |
| Composer | 2.10.1 | `D:\php83\php.exe D:\xampp\php\composer` |
| MariaDB | 10.4.32 (XAMPP) | Port **3310** (not default 3306) |
| Node.js | 22.22.0 | `C:\Program Files\cursor\resources\app\resources\helpers\node.exe` for Vite builds |
| npm | 10.2.4 | Invoke via Node 22 path (see LOCAL_SETUP.md) |
| Frontend | **Vite 8** + Tailwind 4 | Laravel Mix removed |
| npm audit | **0 vulnerabilities** |
| concurrently | 10.0.3 (devDependency; used by `composer run dev`) |
| shell-quote | 1.8.4 (transitive via concurrently) |
| **livewire/livewire** | ^4.3 (Module 1) |
| **livewire/volt** | ^1.10 (Module 1) |
| **livewire/flux** | ^2.14 (Module 1) |
| **laravel/fortify** | ^1.37 (Module 1) |

## Modernisation summary

| Before (Phase 0) | After (Phase 0B) |
|------------------|------------------|
| PHP 8.0.30 | PHP 8.3.31 |
| Laravel 9.52.21 | Laravel 13.15.0 |
| Laravel Mix 6 | Vite 8 |
| 13 composer security advisories | **0 advisories** (`composer audit`) |
| Apache + XAMPP PHP 8.0 URL | `artisan serve` + PHP 8.3 |

## PHP executable

**Always use for this project:**

```bat
D:\php83\php.exe
```

Configuration: `D:\php83\php.ini`

Enabled during Phase 0B: `extension=zip` (was commented out).

Required extensions verified: bcmath, ctype, curl, dom, fileinfo, filter, hash, intl, mbstring, openssl, pcre, PDO, pdo_mysql, session, tokenizer, xml, zip.

## Composer command

```bat
D:\php83\php.exe D:\xampp\php\composer <command>
```

The Composer PHAR at `D:\xampp\php\composer` is executed by PHP 8.3 — not by XAMPP PHP 8.0.

## Laravel 13 selection rationale

- New project with no business feature code — clean skeleton preferred over multi-major upgrade
- PHP 8.3.31 satisfies Laravel 13 requirements
- Laravel 13 provides current security support, Vite 8, and alignment with master architecture “current supported release”
- `composer audit`: no advisories on installed framework

## Database

| Setting | Value |
|---------|-------|
| Connection | `mysql` |
| Host | `127.0.0.1` |
| Port | **3310** (XAMPP MariaDB custom port) |
| Database | `ai_counsellor` |
| Credentials | `root` / empty (local only) |

Schema uses MySQL-compatible types only (no MariaDB-specific features).

## Local development URL

```
http://127.0.0.1:8000
```

Start with:

```bat
cd /d D:\xampp\htdocs\ai_counsellor
D:\php83\php.exe artisan serve --host=127.0.0.1 --port=8000
```

**Do not use** `http://localhost/ai_counsellor/public` for development — Apache is tied to XAMPP PHP 8.0.

## Frontend (Vite)

| Item | Detail |
|------|--------|
| Build command | `npm run build` |
| Dev command | `npm run dev` |
| Manifest | `public/build/manifest.json` (gitignored; build locally) |

**Node version note:** `C:\nvm4w\nodejs` defaults to Node 20.11.1, which is below Vite 8 minimum. Use Node 22.22.0 for builds. `@rolldown/binding-win32-x64-msvc` is in `optionalDependencies` (Windows local workaround only; Linux VPS uses rolldown's Linux binding).

## Environment configuration

| Setting | Value |
|---------|-------|
| `APP_TIMEZONE` | `Asia/Kolkata` |
| `APP_LOCALE` | `en` |
| `APP_FAKER_LOCALE` | `en_IN` |
| `APP_URL` | `http://127.0.0.1:8000` |
| `LOG_LEVEL` | `debug` (local) |

## Stack decisions (unchanged intent)

| Layer | Decision |
|-------|----------|
| Admin UI | Blade + Livewire 3 (Module 1) |
| Public widget | Vanilla JavaScript (Module 2) — `resources/js/widget/embed.js` → `public/build/widget.js` |
| Cache / queues (local) | Database driver (Laravel 13 default) |
| Production | VPS/cloud; Redis + Reverb |

## Packages not installed

- Livewire, Breeze, Reverb, tenancy packages, permissions packages
- OpenAI, payments, WhatsApp, React, Vue

## Authentication (Module 1 plan)

**Laravel Breeze — `livewire` stack** (official, Laravel 13 compatible, Blade + Livewire). See [AUTHENTICATION_DECISION.md](AUTHENTICATION_DECISION.md).

## Module 4 — knowledge base (implemented)

| Item | Decision |
|------|----------|
| Content format | Plain text only; sanitized server-side (no rich HTML editor) |
| Versioning | Immutable `knowledge_versions` table with `current_version_id` pointer |
| Search | Tenant-scoped SQL `LIKE` on published content only (no vector/AI search) |
| Retrieval contract | `KnowledgeRetrievalContract` for Module 5 integration without provider calls |
| File storage | Private `local` disk; PDF/DOC/DOCX/TXT; no OCR or PDF parsing |
| Fees | Integer minor units + ISO 4217 currency codes |
| New packages | None — uses existing Laravel/PHP stack |

**Test suite:** 102 tests, 237 assertions (Module 4 adds 10 knowledge tests).

## Module 5 — AI orchestration (implemented)

| Item | Decision |
|------|----------|
| Provider contract | `AiProviderContract` + provider-neutral DTOs |
| First provider | OpenAI via Laravel HTTP client (`OpenAiProvider`) |
| Tests without API cost | Built-in `FakeAiProvider`, defaulted in phpunit env |
| Prompting | `AiPromptBuilder` with separated system/tenant/knowledge/user context |
| Retrieval | Existing `KnowledgeRetrievalContract` only (published tenant content) |
| Secrets | Tenant key encrypted at rest; explicit `credential_mode` controls platform fallback (ADR-002) |
| Idempotency | Mandatory server-side key; tenant-scoped `ai_runs.request_uuid`; visitor message linkage |
| Usage logging | `ai_runs` table stores status, latency, token usage, `credential_source`, `attempt_number` |
| Widget integration | `/widget/v1/messages` returns assistant output on success and a separate safe assistant continuity message on provider failure; internal system messages remain non-conversational |
| Dependencies | No new Composer/NPM packages |

**Test suite:** 162 tests, 455 assertions (Module 6 adds platform control plane authorization, tenant ops, AI monitoring, usage, audit, and secret-leakage suites).

## Module 6 — Super Admin control plane (implemented)

| Item | Decision |
|------|----------|
| UI | Extend existing Flux/dark layout via `components.layouts.platform` sidebar — no second admin theme |
| Data layer | `App\Services\Platform\*` for intentional platform-scoped queries |
| Tenant suspension | Reversible; `suspended_by` FK; audited; enforced via `allowsTenantAccess()` |
| Platform settings | `platform_settings` key/value table; encrypted platform OpenAI key |
| Support access | Not implemented in Module 6 (ADR-003) |
| Cost reporting | Tokens and runs only — no pricing config, no currency display |
| Lead qualification | Deferred — control plane delivered as Module 6 per roadmap reorder |

**READY FOR MODULE 7**

## Module 7 — Lead qualification and counsellor workspace (implemented)

| Item | Decision |
|------|----------|
| Counsellor identity | Existing `TenantRole::Staff` + `counsellor_profiles` — no duplicate auth table |
| Workspace routes | `/app/{tenant}/workspace/*` with dedicated layout; separate from `/platform/*` |
| Assignment | Current `assigned_to` on `leads` + immutable `lead_assignments` history |
| Qualification | Deterministic `LeadQualificationEngine` only; AI suggestions deferred |
| Idempotency | `(tenant_id, capture_event_uuid)` and `(tenant_id, source, source_reference)` |
| Deduplication | No mobile/email-only dedup; separate enquiries remain separate leads |
| Activity vs audit | `lead_activities` (operational) vs `audit_logs` (security) — ADR-004 |
| Notifications | In-app `lead_notifications` table only |
| UI | Extend existing Flux tenant/workspace layouts — no second design system |

**Test suite:** 174 tests, 486 assertions (Module 6 adds platform control plane authorization, tenant ops, AI monitoring, usage, audit, and secret-leakage suites).

## Module 9 — Human agent live conversations (implemented)

| Item | Decision |
|------|----------|
| Real-time delivery | Bounded HTTP polling (widget 5s, Livewire `wire:poll.5s`) — no Reverb/Echo |
| Conversation modes | `ConversationMode` enum + `ConversationTransitionService` |
| Ownership | `human_owner_id` + `conversation_handoffs` history; `lockForUpdate` on claim |
| AI during human mode | Provider calls skipped; resume is explicit |
| Widget sync | `GET /widget/v1/messages/poll?after={uuid}` — public roles only |
| Suggested replies | Deferred; `ai_runs.purpose` reserved |

**Test suite:** 182 tests, 503 assertions.

## Module 9 — Subscription and usage enforcement (implemented)

| Item | Decision |
|------|----------|
| Payment processing | **Deferred** to Module 10 |
| Plans | Platform `plans` + `plan_features`; seeded via `PlansSeeder` |
| Enforcement | `EntitlementResolver` + middleware + service guards |
| AI limits | `tenant_usage_counters` reserve/confirm before provider call |
| Widget | Safe unavailable messaging; no billing leakage |
| Maintenance | `subscriptions:maintain` (daily schedule) |

**Test suite:** 198 tests, 532 assertions.

**READY FOR MODULE 10 (Payments)**

## Module 10 — Payments (implemented)

| Item | Decision |
|------|----------|
| Provider | Razorpay first; `FakePaymentProvider` for tests/local |
| Abstraction | `PaymentProviderContract` + billing services (ADR-007) |
| Money | Integer `amount_minor` on plans and payment records |
| Activation | `BillingService` → `SubscriptionLifecycleService` only |
| Webhooks | `POST /webhooks/payments/{provider}`; raw body signature |
| Refunds | Deferred; schema readiness only |
| Receipts | HTML payment receipt; not tax invoice |

**Test suite:** 222 tests, 584 assertions.

**READY FOR MODULE 11**

## Module 11 — WhatsApp (implemented)

| Item | Decision |
|------|----------|
| Provider | Meta WhatsApp Cloud API; `FakeMessagingProvider` for tests |
| Abstraction | `MessagingProviderContract` + messaging services (ADR-008) |
| Webhooks | `GET|POST /webhooks/messaging/{provider}`; phone-number tenant resolution |
| Credentials | Per-tenant encrypted token + app secret |
| Session window | 24-hour Meta customer-care policy; templates outside window |
| Processing | Synchronous (no queue worker required locally) |

**Test suite:** 247 tests, 659 assertions.

**READY FOR MODULE 12 (Email)**
