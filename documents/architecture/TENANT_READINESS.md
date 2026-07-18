# Tenant Readiness Boundaries

## Ownership model

Every operational record is tenant-owned. Resources that originate from a web or app widget are also tenant-site-owned when a site can be identified.

Tenant-site-owned resources include widget keys, widget sessions, widget conversations, widget leads, site-specific knowledge items, site domains, and tenant-site counsellor assignments. Services that accept both a tenant and a site must resolve the site through `TenantSiteOwnershipService` before writing. Passing Tenant A with Tenant B's site is rejected even if a controller, policy, or Livewire component has already authorized the request.

Tenant-owned configuration remains tenant-wide in this phase: branding, greeting and widget launcher/card settings, AI provider/model/persona, catalogue data, and office hours. This P0 work does not redesign those records as site-specific.

## Fresh tenant provisioning

`FreshTenantProvisioningService` is the canonical, idempotent provisioning path. `TenantLifecycleService::createTenant` invokes it inside the tenant-creation transaction before an owned tenant is activated. A provisioning exception rolls back creation and cannot leave an active, partially ready tenant.

Provisioning ensures:

- a generated tenant UUID and unique slug;
- the owner membership supplied to the lifecycle service;
- existing trial/subscription behavior;
- one default site for a fresh tenant;
- one active, non-rotated widget key for that site;
- one tenant settings row and one widget settings row with neutral defaults;
- one office-hours row for every day, without replacing customized rows;
- no tenant AI configuration or tenant-owned provider secret by default;
- no copied prompt, branding, knowledge, lead, visitor, conversation, message, or AI-run data.

The service uses create-if-missing behavior. Re-running it does not rotate active keys, duplicate records, or overwrite existing customization. Existing lazy configuration and default-site resolvers remain available for tenants created before this provisioning path.

## Widget continuation origin rules

Starting a widget session resolves the widget key's server-owned tenant and site. Continuation requests resolve only the random bearer token's hashed server-side session; client-supplied `tenant_id`, `tenant_site_id`, and domain values are never authoritative.

Continuation requests must provide a well-formed HTTP(S) `Origin`. A well-formed `Referer` is accepted only for safe GET/HEAD continuation requests when `Origin` is absent. A malformed or present-but-invalid `Origin` never falls back to `Referer`. The normalized request host must:

1. equal the host stored when the session began;
2. remain allowed for that exact tenant site; and
3. belong to the session's tenant/site pair.

Missing, malformed, cross-tenant, and wrong-site origins receive the same non-enumerating 403 response. Exact local origins configured in `widget.local_origins` remain available only when local origins are enabled. Session tokens remain random, stored as hashes, expiry-bound, and invalid when their widget key is revoked.

Origin checks constrain browser use of a session. They do not make a leaked bearer token safe from a non-browser client that can spoof HTTP headers.

## Intentional nullable `tenant_site_id`

The following remain intentionally tenant-global or nullable for compatibility:

- knowledge items with `tenant_site_id = null` are tenant-wide and are returned alongside knowledge for the current site;
- manual and non-widget leads may be tenant-wide when no source conversation or site is known;
- non-widget messaging conversations currently remain tenant-wide;
- legacy rows may remain nullable until the compatible default-site backfill links them;
- tenant-site access logs permit nullable tenant/site IDs so invalid and pre-resolution requests can be recorded safely.

Imports are tenant-owned. They create tenant-global knowledge unless a validated tenant-site association is explicitly supplied through the knowledge service.

## Database constraints and P1 work

P0 enforces tenant/site ownership in services and retains existing single-column foreign keys. Composite database foreign keys such as `(tenant_id, tenant_site_id)` are deferred to P1 because existing nullable and legacy rows require a compatibility audit and staged data validation first. P1 should add compatible unique parent keys, audit every nullable row, validate existing data, and introduce composite constraints separately with rollback and production migration plans.
