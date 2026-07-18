# Local Setup (XAMPP + PHP 8.3)

**Last updated:** 2026-06-15 (Module 8 — complete)

## Stack

| Component | Version | Notes |
|-----------|---------|-------|
| PHP (project) | 8.3.31 | `D:\php83\php.exe` |
| PHP (XAMPP, other projects) | 8.0.30 | `D:\xampp\php\php.exe` — **not used for AI Counsellor** |
| Laravel | 13.15.0 | |
| MariaDB | 10.4.32 | XAMPP — port **3310** |
| Node.js (Vite builds) | 22.22.0 | See Node section below |
| Composer | 2.10.1 | Via PHP 8.3 |

## Project location

```
D:\xampp\htdocs\ai_counsellor
```

## Local development URL

```
http://127.0.0.1:8000
```

Start the server:

```bat
cd /d D:\xampp\htdocs\ai_counsellor
D:\php83\php.exe artisan serve --host=127.0.0.1 --port=8000
```

### Why not Apache / `localhost/ai_counsellor/public`?

XAMPP Apache is configured for PHP 8.0.30. This project requires PHP 8.3.31. Using `artisan serve` with `D:\php83\php.exe` avoids modifying XAMPP Apache or affecting other projects.

Optional future step: configure a separate Apache vhost pointing to PHP 8.3 — requires explicit owner permission.

---

## Prerequisites

1. PHP 8.3.31 at `D:\php83\` (see [PHP_UPGRADE_GUIDE.md](PHP_UPGRADE_GUIDE.md))
2. XAMPP MySQL/MariaDB running (XAMPP Control Panel)
3. Node.js 22.12+ for Vite builds
4. Composer PHAR at `D:\xampp\php\composer`

---

## Initial setup

### 1. PHP dependencies

```bat
cd /d D:\xampp\htdocs\ai_counsellor
D:\php83\php.exe D:\xampp\php\composer install
```

### 2. Environment

Copy if needed:

```bat
copy .env.example .env
D:\php83\php.exe artisan key:generate
```

Key `.env` values:

| Variable | Value |
|----------|-------|
| `APP_NAME` | AI Counsellor |
| `APP_URL` | http://127.0.0.1:8000 |
| `APP_TIMEZONE` | Asia/Kolkata |
| `DB_PORT` | **3310** |
| `DB_DATABASE` | ai_counsellor |
| `DB_USERNAME` | root |
| `DB_PASSWORD` | (empty) |

### 3. Database

Ensure MariaDB is running, then create database if missing:

```sql
CREATE DATABASE IF NOT EXISTS ai_counsellor
CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Connect via CLI:

```bat
D:\xampp\mysql\bin\mysql.exe -u root -P 3310
```

Run migrations:

```bat
D:\php83\php.exe artisan migrate
```

### 4. Frontend assets (Vite)

```powershell
$node = "C:\Program Files\cursor\resources\app\resources\helpers\node.exe"
$npm = "C:\nvm4w\nodejs\node_modules\npm\bin\npm-cli.js"
& $node $npm install
& $node $npm run build
```

**Node version:** Vite 8 requires Node `^20.19.0` or `>=22.12.0`. The nvm default (`C:\nvm4w\nodejs`) is Node 20.11.1 — invoke npm through Node 22 as shown above.

### Rolldown platform binding (Windows local workaround)

Vite 8 uses `rolldown`, which installs platform bindings as optional dependencies. On Windows, npm may fail to install the binding due to a known optional-dependency bug.

This project declares in `package.json`:

```json
"optionalDependencies": {
  "@rolldown/binding-win32-x64-msvc": "1.0.3"
}
```

| Platform | Binding installed |
|----------|-------------------|
| Windows (local) | `@rolldown/binding-win32-x64-msvc` |
| Linux VPS (production build) | `@rolldown/binding-linux-x64-gnu` via `rolldown` — automatic |

This Windows entry is a **local dev workaround only**, not a production Linux requirement.

If a clean install fails on Windows:

```powershell
Remove-Item -Recurse -Force node_modules
Remove-Item package-lock.json
& $node $npm install --include=optional
```

### 5. Verify

```bat
D:\php83\php.exe artisan --version
D:\php83\php.exe artisan test
D:\php83\php.exe artisan serve --host=127.0.0.1 --port=8000
```

Open `http://127.0.0.1:8000` — expect HTTP 200.

---

## Super-admin bootstrap (local only)

```bat
D:\php83\php.exe artisan platform:create-super-admin
```

Interactive hidden password prompt with confirmation. **Do not pass passwords on the command line.**

Optional temporary local bootstrap (unset immediately after use):

```bat
set PLATFORM_BOOTSTRAP_PASSWORD=your-local-only-password
D:\php83\php.exe artisan platform:create-super-admin --name="Admin" --email=admin@example.test
set PLATFORM_BOOTSTRAP_PASSWORD=
```

Log in at `/login`, then open the Platform Super Admin control plane at `/platform` (overview).

Platform routes (all require verified super-admin account):

| Path | Purpose |
|------|---------|
| `/platform` | Overview dashboard |
| `/platform/tenants` | Tenant management |
| `/platform/ai-operations` | AI run monitoring |
| `/platform/usage` | Token and run usage |
| `/platform/audit-logs` | Audit log viewer |
| `/platform/settings` | Platform settings |
| `/platform/failed-runs` | Failed AI runs (filtered) |
| `/platform/system-health` | System health checks |

### HTTP smoke verification

1. `D:\php83\php.exe artisan serve --host=127.0.0.1 --port=8000`
2. Open `http://127.0.0.1:8000/` and `/login` (expect 200)
3. Authenticate via the Livewire login form
4. Verify platform (`/platform`) and tenant (`/app/{uuid}/dashboard`) pages
5. Automated: `D:\php83\php.exe artisan test --filter=AuthenticatedHttpSmokeTest`

---

## Composer command reference

```bat
D:\php83\php.exe D:\xampp\php\composer install
D:\php83\php.exe D:\xampp\php\composer update
D:\php83\php.exe D:\xampp\php\composer audit
```

Never use `D:\xampp\php\php.exe` for this project.

---

## Module 2 widget (local)

After `npm run build`, the embed script is at `public/build/widget.js`.

1. Log in as tenant owner/admin → **Chat widget** (`/app/{tenant_uuid}/widget`)
2. Create a widget key and add/verify domain `127.0.0.1` (or rely on `WIDGET_ALLOW_LOCAL_ORIGINS=true`)
3. Open demo pages:
   - `http://127.0.0.1:8000/widget-demo/static.html`
   - `http://127.0.0.1:8000/widget-demo/php/`
   - `http://127.0.0.1:8000/widget-demo/wordpress.html`
4. Replace `YOUR_WIDGET_KEY` in the demo HTML with your `wk_…` key

Optional `.env` overrides:

| Variable | Default | Purpose |
|----------|---------|---------|
| `WIDGET_ALLOW_LOCAL_ORIGINS` | unset (fail-closed outside local/testing) | Set `true` only for local embed testing |
| `WIDGET_SESSION_TTL_MINUTES` | `120` | Widget session lifetime |

Gateway API base: `http://127.0.0.1:8000/widget/v1`

**Production:** set `WIDGET_ALLOW_LOCAL_ORIGINS=false` and verify all embed domains in the tenant widget admin UI.

## Module 3 configuration (local)

Tenant owners/admins configure branding, assistant, office hours and catalogues at `/app/{tenant_uuid}/configuration`.

After `php artisan storage:link`, uploaded logos are served from `public/storage/tenant-logos/…`.

## Module 4 knowledge base (local)

Tenant owners/admins manage knowledge at `/app/{tenant_uuid}/knowledge`:

| Page | Route suffix |
|------|--------------|
| Overview | `/knowledge` |
| Knowledge items | `/knowledge/items` |
| Fees | `/knowledge/fees` |
| Eligibility rules | `/knowledge/eligibility` |
| Source documents | `/knowledge/documents` |
| Course–institution offerings | `/knowledge/course-institutions` |

Private source documents are stored on the `local` disk (not publicly web-accessible). Authorized downloads use `/app/{tenant_uuid}/knowledge/documents/{uuid}/download`.

Widget published-knowledge search (requires valid widget session):

```
GET http://127.0.0.1:8000/widget/v1/knowledge/search?q=passport
Authorization: Bearer {session_token}
Origin: http://127.0.0.1:8000
```

Only **published** knowledge items appear in search results. Drafts and archived content are excluded.

Automated coverage: `D:\php83\php.exe artisan test --filter=KnowledgeBaseTest`

## Module 5 AI orchestration (local)

Tenant owners/admins manage AI settings at `/app/{tenant_uuid}/ai/configuration`.

Recommended local `.env` placeholders:

| Variable | Example |
|----------|---------|
| `AI_DEFAULT_PROVIDER` | `openai` |
| `AI_REQUEST_TIMEOUT` | `15` |
| `OPENAI_API_KEY` | `your-openai-api-key` |
| `OPENAI_MODEL` | `gpt-4o-mini` |

For local/offline automated tests, the suite uses a fake provider (`AI_DEFAULT_PROVIDER=fake` in `phpunit.xml`) so tests do not call real external APIs.

Widget AI reply endpoint remains:

```
POST http://127.0.0.1:8000/widget/v1/messages
Authorization: Bearer {session_token}
Origin: http://127.0.0.1:8000
Content-Type: application/json

{
  "body": "What are your fees?",
  "request_id": "uuid-optional-idempotency-key"
}
```

`request_id` is optional. The server always assigns/enforces an idempotency key (client UUID or visitor-message UUID) and returns the existing assistant reply for duplicate submissions.

Credential modes on `/app/{tenant}/ai/configuration`:

- `tenant_key_required`
- `platform_managed`
- `tenant_key_with_explicit_platform_fallback`

If provider configuration is missing or the provider fails, the API returns a safe user-visible `assistant` continuity response. Provider details remain hidden, the failed `ai_runs` row keeps `message_id = null`, and the continuity response is not treated as successful provider output.

---

## Module 7 — Leads and counsellor workspace (local)

### Tenant Admin (Owner/Admin)

| Page | Route |
|------|-------|
| Leads | `/app/{tenant_uuid}/leads` |
| Create lead | `/app/{tenant_uuid}/leads/create` |
| Counsellors | `/app/{tenant_uuid}/counsellors` |

### Counsellor (Staff)

Staff members are redirected to the workspace after login:

| Page | Route |
|------|-------|
| Dashboard | `/app/{tenant_uuid}/workspace` |
| My leads | `/app/{tenant_uuid}/workspace/leads` |
| Follow-ups | `/app/{tenant_uuid}/workspace/follow-ups` |

### Widget lead capture

```
POST http://127.0.0.1:8000/widget/v1/leads
Authorization: Bearer {session_token}
Origin: http://127.0.0.1:8000
Content-Type: application/json

{
  "full_name": "Visitor Name",
  "mobile": "9876543210",
  "enquiry_summary": "Interested in study abroad",
  "capture_event_uuid": "uuid-for-idempotency"
}
```

Duplicate submissions with the same `capture_event_uuid` return the same `lead_reference` without creating a second lead.

Automated coverage:

```bat
D:\php83\php.exe artisan test --filter=LeadQualificationWorkspaceTest
```

## Module 8 — Human agent live conversations (local)

### Counsellor workspace

| Page | Route |
|------|-------|
| Conversations inbox | `/app/{tenant_uuid}/workspace/conversations` |
| Live chat | `/app/{tenant_uuid}/workspace/conversations/{conversation_uuid}` |

Uses Livewire polling (5s) — no WebSocket server required.

### Tenant admin supervision

| Page | Route |
|------|-------|
| Conversations | `/app/{tenant_uuid}/conversations` |
| Supervision / convert to lead | `/app/{tenant_uuid}/conversations/{conversation_uuid}` |

### Widget handoff and polling

```
POST http://127.0.0.1:8000/widget/v1/handoff
Authorization: Bearer {session_token}
Origin: http://127.0.0.1:8000

{ "handoff_request_uuid": "uuid-for-idempotency" }
```

```
GET http://127.0.0.1:8000/widget/v1/messages/poll?after={message_uuid}
Authorization: Bearer {session_token}
Origin: http://127.0.0.1:8000
```

Rebuild widget after changes: `npm run build` (updates `public/build/widget.js`).

Automated coverage:

```bat
D:\php83\php.exe artisan test --filter=SubscriptionEnforcementTest
```

## Module 9 — Subscription and usage enforcement

Seed plans locally:

```bat
D:\php83\php.exe artisan db:seed --class=PlansSeeder
```

Assign trial or activate via platform UI: `/platform/tenants/{tenant}/subscription`

Tenant subscription page: `/app/{tenant_uuid}/subscription` (accessible when expired)

Maintenance command (also scheduled daily):

```bat
D:\php83\php.exe artisan subscriptions:maintain
```

## Module 10 — Payments

Automated tests use `FakePaymentProvider` (`FAKE_PAYMENT_ENABLED=true` in `phpunit.xml`). **No real payment API calls during tests.**

Optional `.env` placeholders (do not commit live credentials):

| Variable | Purpose |
|----------|---------|
| `PAYMENT_ENVIRONMENT` | `test` or `live` |
| `PAYMENT_DEFAULT_PROVIDER` | `razorpay` (production) |
| `FAKE_PAYMENT_KEY_SECRET` | Local/test fake signing |
| `FAKE_PAYMENT_WEBHOOK_SECRET` | Local webhook tests |
| `RAZORPAY_KEY_ID` | Razorpay dashboard (test mode for local) |
| `RAZORPAY_KEY_SECRET` | Server-side only |
| `RAZORPAY_WEBHOOK_SECRET` | Webhook signature |

Configure via Platform Settings UI (`/platform/settings`) or encrypted `platform_settings` rows.

Webhook endpoint (Razorpay dashboard):

```
http://127.0.0.1:8000/webhooks/payments/razorpay
```

For local fake adapter tests:

```
http://127.0.0.1:8000/webhooks/payments/fake
```

1. Seed plans: `D:\php83\php.exe artisan db:seed --class=PlansSeeder`
2. Set plan pricing on `/platform/plans/{plan}` (amount in paise, mark purchasable)
3. Enable payments in Platform Settings (test mode recommended)
4. Tenant checkout: `/app/{tenant_uuid}/subscription/plans`

Reconciliation (expire abandoned orders):

```bat
D:\php83\php.exe artisan payments:reconcile
```

Payment module tests:

```bat
D:\php83\php.exe artisan test --filter=PaymentModuleTest
```

Manual platform subscription assignment (Module 9) remains available and separate from payment checkout.

---

## Module 11 — WhatsApp (local)

Webhook URLs:

```
http://127.0.0.1:8000/webhooks/messaging/meta
```

For automated tests only:

```
http://127.0.0.1:8000/webhooks/messaging/fake
```

### Tenant setup

1. Professional or Enterprise plan with `whatsapp_integration` entitlement
2. Tenant Admin → **Integrations → WhatsApp**
3. Enter Meta **Phone number ID**, access token, and app secret
4. Copy webhook URL and verify token into the Meta developer app
5. Subscribe to `messages` webhook field

### Meta developer app (production checklist — not verified in CI)

- Create Meta app with WhatsApp product
- Configure callback URL and verify token
- Add `messages` webhook subscription
- Request required permissions and complete Meta business verification separately
- Use test phone numbers in development

### Environment variables

| Variable | Purpose |
|----------|---------|
| `MESSAGING_DEFAULT_PROVIDER` | `meta` (default) |
| `MESSAGING_SERVICE_WINDOW_HOURS` | Customer-care window (default 24) |
| `FAKE_MESSAGING_ENABLED` | `true` in `phpunit.xml` for tests |
| `FAKE_MESSAGING_APP_SECRET` | HMAC secret for fake webhook tests |

### Processing model

Inbound webhooks are verified, deduplicated, and processed **synchronously** in the HTTP request. No queue worker is required for local development.

### Messaging module tests

```bat
D:\php83\php.exe artisan test tests/Feature/Messaging/MessagingModuleTest.php
```

No production Meta credentials or external API calls are used in automated tests.

---

## Backup locations

| Item | Path |
|------|------|
| Phase 0 backup | `D:\xampp\htdocs\ai_counsellor_phase0_backup` |
| Git baseline | commits `776a25b`, `f89128b` |

---

## Troubleshooting

| Issue | Resolution |
|-------|------------|
| MySQL connection refused | Start MySQL in XAMPP Control Panel |
| Wrong port | XAMPP MariaDB uses port **3310**, not 3306 |
| Vite build fails (Node version) | Use Node 22.12+ |
| Vite rolldown binding error | Run `npm install` with Node 22; binding package is in devDependencies |
| Apache shows old Laravel/PHP errors | Use `artisan serve` with PHP 8.3 instead |

## Security reminder

- Never commit `.env`
- Local empty root password is for development only
