# P1 Tenant/Site Database Integrity

## Scope and rule

P1 adds database enforcement for rows that directly store both `tenant_id` and `tenant_site_id`:

```text
FOREIGN KEY (tenant_id, tenant_site_id)
REFERENCES tenant_sites (tenant_id, id)
```

The parent key is the named unique index `tenant_sites_tenant_id_id_unique`. All participating columns are Laravel `foreignId`/`id` columns: unsigned `BIGINT` on MySQL/MariaDB and `INTEGER` in the isolated SQLite test database. The production migration accepts only the `mysql` driver (including MariaDB) and the SQLite test driver. For MySQL/MariaDB it verifies InnoDB and matching unsigned `BIGINT` column definitions before changing schema.

A composite foreign key is checked only when every child-key column is non-null. All constrained tables already require `tenant_id`, so a non-null site cannot bypass validation with a null tenant. No `CHECK` constraint is needed for the constrained tables. Existing nullable `tenant_site_id` columns remain nullable.

## Direct tenant/site inventory

| Table | Tenant/site columns | Existing keys and indexes before P1 | Parent and delete/update behavior | Null-site meaning | P1 decision |
| --- | --- | --- | --- | --- | --- |
| `tenant_sites` | `tenant_id` required; `id` required | PK `id`; unique `uuid`; indexes `(tenant_id,status)` and `(tenant_id,is_default)`; tenant FK to `tenants` | Tenant delete `RESTRICT` | N/A; this is the parent | Add unique `(tenant_id,id)` as `tenant_sites_tenant_id_id_unique` |
| `tenant_site_domains` | `tenant_site_id` required; no duplicate `tenant_id` | FK to `tenant_sites`; unique `(tenant_site_id,normalized_domain)`; index `(normalized_domain,verification_status)` | Site delete `CASCADE` | Not allowed | Excluded: ownership is inherited unambiguously from the site; adding `tenant_id` would denormalize |
| `tenant_site_users` | Both required | Tenant/site/user FKs all `CASCADE`; unique `(tenant_site_id,user_id)`; index `(tenant_id,user_id)` | Site delete remains `CASCADE`; update `RESTRICT` | Not allowed | Add `(tenant_id,tenant_site_id)` index and composite FK `tsu_tenant_site_fk` |
| `widget_keys` | Tenant required; site nullable | Tenant FK `RESTRICT`; site FK `SET NULL`; indexes `(tenant_id,status)` and `(tenant_id,tenant_site_id)` | Composite FK `wk_tenant_site_fk`, hard delete/update `RESTRICT` | Legacy compatibility; new provisioning supplies a site | Constrained |
| `widget_sessions` | Tenant required; site nullable | Tenant/conversation/visitor/key FKs `RESTRICT`; site FK `SET NULL`; indexes token/expiry, `(tenant_id,conversation_id)`, `(tenant_id,tenant_site_id)` | Composite FK `ws_tenant_site_fk`, hard delete/update `RESTRICT` | Legacy compatibility; new sessions resolve a site | Constrained |
| `conversations` | Tenant required; site nullable | Tenant/visitor FKs `RESTRICT`; site, lead, messaging links use `SET NULL`; tenant/status, tenant/visitor, tenant/site and human-mode indexes | Composite FK `conv_tenant_site_fk`, hard delete/update `RESTRICT` | Legacy and non-site channel compatibility | Constrained |
| `leads` | Tenant required; site nullable | Tenant FK `RESTRICT`; conversation/site FKs `SET NULL`; tenant reference/status/assignment/time indexes | Composite FK `leads_tenant_site_fk`, hard delete/update `RESTRICT` | Tenant-global/manual legacy leads remain valid | Constrained |
| `knowledge_items` | Tenant required; site nullable | Tenant FK `RESTRICT`; site and catalogue links use `SET NULL`; tenant status/type, locale and tenant/site indexes | Composite FK `ki_tenant_site_fk`, hard delete/update `RESTRICT` | Intentional tenant-global knowledge | Constrained |
| `tenant_site_access_logs` | Both nullable | Tenant/site/key FKs `SET NULL`; indexes `(tenant_id,created_at)`, `(tenant_site_id,created_at)`, and domain/action/time | Partial historical request context is intentional | Both null is allowed; site without tenant or a cross-tenant pair is blocking in the audit | Audit-only. A composite `SET NULL` would also erase `tenant_id`; `RESTRICT` would change telemetry-retention semantics. Product decision required before constraining |

The five nullable operational relationships previously used single-column `tenant_site_id` foreign keys with `ON DELETE SET NULL`. MySQL/MariaDB cannot set only one column of a composite child key to null. P1 therefore uses `RESTRICT` for hard deletes so tenant ownership cannot be erased or made inconsistent. `tenant_sites` uses soft deletes in normal operation, so normal site retirement is unchanged. A deliberate hard delete now requires operators to detach or resolve referencing rows first. No cascade was added to operational data. The site-user pivot retains its existing cascade behavior.

## Indirect ownership inventory

These tables contain one of the requested relationship columns, but site ownership is inherited. P1 does not add duplicate site columns or unrelated composite keys.

| Table(s) | Direct columns and existing relationship | Site ownership path | Existing relevant indexes/FK behavior | Composite site FK decision |
| --- | --- | --- | --- | --- |
| `visitors` | Required `tenant_id`; tenant delete `RESTRICT` | Visitor -> conversations -> site | `(tenant_id,fingerprint_hash)` | No site column; do not denormalize |
| `messages` | Required `tenant_id`, `conversation_id`; both FKs `RESTRICT` | Message -> conversation -> site | `(conversation_id,created_at)`, `(tenant_id,conversation_id)`, tenant/conversation/request UUID unique | No P1 site constraint; a tenant/conversation composite FK is a separate integrity phase |
| `ai_runs` | Required `tenant_id`, `conversation_id`; nullable message links | AI run -> conversation -> site | `(tenant_id,created_at)`, `(tenant_id,conversation_id)`, triggering-message/status | No P1 site constraint; indirect tenant/message consistency remains a separate decision |
| `knowledge_versions` | Required `tenant_id`, `knowledge_item_id`; both `RESTRICT` | Version -> knowledge item -> optional site | Unique `(knowledge_item_id,version_number)`; `(tenant_id,knowledge_item_id)` | No duplicate site column; future tenant/item composite FK may be considered separately |
| `documents` | Required `tenant_id`; nullable `knowledge_item_id` with `SET NULL` | Document -> optional knowledge item -> optional site | `(tenant_id,knowledge_item_id)` | Standalone uploaded documents are intentionally tenant-global; no site column |
| `knowledge_fees` | Required `tenant_id`; nullable item/service/course/institution links with `SET NULL` | Optional knowledge item or tenant catalogue | `(tenant_id,status)` | No site column; catalogue/link tenant integrity is separate |
| `eligibility_rules` | Required `tenant_id`; nullable service/course links with `SET NULL` | Tenant catalogue | `(tenant_id,status,priority)` | No site column |
| `course_institution` | Required `tenant_id`, course and institution links, all `RESTRICT` | Tenant catalogue | Unique `(tenant_id,course_id,institution_id)` | No site column; possible tenant/catalogue composite keys are outside P1 |
| `lead_assignments`, `lead_activities`, `lead_notes`, `lead_follow_ups`, `lead_tasks` | Required `tenant_id` and `lead_id`; both `RESTRICT` | Child -> lead -> optional site | Tenant/lead indexes plus assignment/status/time indexes | No duplicate site column; tenant/lead composite constraints are separate |
| `lead_notifications` | Required `tenant_id`; nullable `lead_id` and `conversation_id`, both `SET NULL` | Optional lead/conversation -> optional site | `(tenant_id,user_id,read_at)` | No site column; notification can survive parent removal |
| `conversation_handoffs`, `conversation_activities`, `conversation_read_states` | Required `tenant_id` and `conversation_id`; both `RESTRICT` | Child -> conversation -> optional site | Tenant/conversation/user/current/time indexes | No duplicate site column; tenant/conversation composite constraints are separate |
| `messaging_events` | Nullable `tenant_id`, conversation and message links with `SET NULL` | Optional conversation -> optional site | `(tenant_id,created_at)`, integration/time | Partial webhook history is intentional; no site column |
| `tenant_site_access_logs` | Nullable `widget_key_id` in addition to direct tenant/site fields | Optional key -> site | Key FK `SET NULL` | Audited directly as described above |
| `knowledge_import_rows` | Required `knowledge_import_id`; no tenant column | Row -> knowledge import -> tenant | `(knowledge_import_id,status)`; import delete `CASCADE` | No site column or denormalization |

There are currently no persisted `widget_session_id` or `knowledge_document_id` columns. `KnowledgeDocument` maps to the `documents` table. Conversation/lead linkage is bidirectional and nullable: `leads.conversation_id` and `conversations.lead_id` both use `SET NULL`; P1 does not add another site copy to their children.

## Tenant-only schema inventory

The following tables contain `tenant_id` but neither a direct site reference nor one of the indirect ownership identifiers above. Their tenant foreign keys already establish direct tenant ownership; `(tenant_id,tenant_site_id)` is not applicable.

| Tables | Tenant nullability and FK delete behavior | Existing tenant-oriented index/uniqueness |
| --- | --- | --- |
| `tenant_user` | Required, `RESTRICT` | Unique `(tenant_id,user_id)`; `(tenant_id,status)` |
| `audit_logs` | Nullable, `SET NULL` | `(tenant_id,action)` |
| `tenant_notes` | Required, `RESTRICT` | `tenant_id` |
| `tenant_widget_settings`, `tenant_settings`, `tenant_ai_configs` | Required, `RESTRICT` | Unique `tenant_id` (AI config also `(tenant_id,enabled)`) |
| `tenant_domains` | Required, `RESTRICT` | Unique `(tenant_id,domain)`; `(tenant_id,status)` |
| `tenant_office_hours` | Required, `RESTRICT` | Unique `(tenant_id,day_of_week)` |
| `services`, `courses`, `institutions`, `locations` | Required, `RESTRICT` | Unique `(tenant_id,slug)`; `(tenant_id,status,sort_order)` |
| `lead_qualification_rules` | Required, `RESTRICT` | Unique `tenant_id` |
| `counsellor_profiles` | Required, `RESTRICT` | `(tenant_id,membership_id)`; membership unique |
| `knowledge_imports` | Required, `RESTRICT` | `(tenant_id,created_at)`, `(tenant_id,status)` |
| `subscriptions` | Required, `CASCADE` | Unique `tenant_id` |
| `subscription_events` | Required, `CASCADE` | `(tenant_id,created_at)` |
| `tenant_entitlement_overrides` | Required, `CASCADE` | Unique `(tenant_id,feature)` |
| `tenant_usage_counters` | Required, `CASCADE` | Unique tenant/metric/period; tenant/metric/end index |
| `subscription_usage_warnings` | Required, `CASCADE` | Tenant/subscription/metric/period uniqueness |
| `payment_orders`, `payments` | Required, `CASCADE` | Tenant/status/time indexes plus provider idempotency uniqueness |
| `payment_events` | Nullable, `SET NULL` | Parent payment/order time indexes |
| `tenant_messaging_integrations` | Required, `CASCADE` | Unique `tenant_id`; provider/phone uniqueness |
| `messaging_contacts`, `messaging_templates` | Required, `CASCADE` | Tenant/channel or integration/template uniqueness |
| `tenant_plan_change_requests` | Required, `RESTRICT` | `(tenant_id,status)` |
| `subscription_periods`, `offline_payments` | Required, `CASCADE` | Tenant/time or tenant/payment-method/reference indexes |

Platform-global tables and webhook-ingress tables without any requested ownership column are outside this inventory.

## Read-only preflight command

```powershell
& "D:\php83\php.exe" artisan tenant-integrity:audit
& "D:\php83\php.exe" artisan tenant-integrity:audit --json --limit=20
```

The command performs `SELECT` queries only. It has no fix mode and never selects message bodies, knowledge content, uploaded file data, visitor details, credentials, tokens, or API keys. Detail rows contain only table, row primary key, `tenant_id`, `tenant_site_id`, and violation type. `--limit` caps displayed safe identifiers per table/category from 0 through 1000; counts always cover all matching rows.

Categories are:

- `tenant_site_mismatch`: the site exists but belongs to another tenant;
- `site_missing`: a non-null site id has no `tenant_sites` parent;
- `tenant_missing_for_site`: a site is present while the tenant is null;
- `required_site_missing`: the required site-user pivot has a null site.

Exit codes:

- `0`: no blocking violations were found;
- `1`: one or more blocking violations were found;
- `2`: command usage is invalid, such as an out-of-range limit.

Tables or columns absent in an older deployment state are reported as skipped without causing a query failure. A safe cPanel cron example is:

```sh
cd /home/ACCOUNT/app && /usr/local/bin/php artisan tenant-integrity:audit --limit=20 --no-ansi
```

The cron entry must use the hosting account's verified PHP 8.3 executable and application path.

## Migration guard and ordering

The migration performs all read-only validation before its first schema operation. It aborts with table/category counts only when it finds blocking rows; it never repairs, deletes, rewrites, backfills, or creates tenant data. It also fails before DDL when a required table/column, legacy foreign key, engine, or column type is incompatible.

Apply order:

1. verify required schema and engine metadata;
2. count all blocking legacy rows for the six constrained tables;
3. add unique parent index `(tenant_id,id)`;
4. replace each single-site foreign key with its named composite foreign key;
5. add the explicit site-user child index.

Rollback order:

1. drop every child composite foreign key in reverse order;
2. restore the original single-column site foreign keys and delete actions;
3. drop the P1-only site-user child index;
4. drop the parent unique index.

MySQL/MariaDB DDL can auto-commit. The pre-DDL structural and data guards minimize partial application, but an infrastructure-level DDL failure still requires inspection of migration status and constraint metadata before retrying. Do not blindly rerun or manually edit customer records.

## Violation handling and deployment sequence

1. Deploy application code containing the read-only command without running the new migration automatically.
2. Run `tenant-integrity:audit` and retain its safe summary.
3. If exit code is non-zero, stop. Investigate each identifier against authoritative tenant/site ownership and perform separately reviewed manual remediation. Never infer ownership solely from the mismatched row.
4. In a disposable isolated MySQL/MariaDB test database, apply the full migration chain and run the opt-in schema assertion described below.
5. Re-run the audit against the deployment database. Proceed only when it returns `0` and no tables needed for the migration were skipped.
6. Apply the migration through the normal controlled deployment process.
7. Re-run the audit and verify named constraint metadata.

No command in this procedure automatically alters customer records.

## MySQL/MariaDB-specific verification

The default PHPUnit environment uses SQLite `:memory:`. It proves portable composite foreign-key behavior, nullable composite semantics, guard behavior, rollback order, and fresh reapplication. It does not prove InnoDB metadata, unsigned attributes, or retained constraint names.

`tests/Feature/Tenancy/MySqlTenantSiteIntegritySchemaTest.php` is an opt-in, read-only schema assertion for a pre-migrated isolated MySQL/MariaDB database. It is skipped unless `TENANT_INTEGRITY_MYSQL_TEST=1`, requires `APP_ENV=testing`, requires the `mysql` driver, and refuses a database name that does not contain `test` or `testing`. It verifies the parent unique index and all six named composite keys through `information_schema`. Provisioning and migration of that disposable database must be handled separately from normal local and production databases.

MySQL/MariaDB verification is a pre-deployment requirement; SQLite success alone is not sufficient evidence for production rollout.

## Open product decisions

- Decide whether historical `tenant_site_access_logs` should preserve tenant identity after a site hard delete or instead accept composite `SET NULL` semantics. P1 leaves this table audit-only.
- Decide whether legacy null-site widget keys, sessions, conversations, and leads remain supported indefinitely. P1 preserves them and does not convert columns to non-nullable.
- Tenant/parent mismatches in indirect tables (for example message/conversation, AI run/conversation, lead child/lead, and knowledge version/item) are not site-pair mismatches and require a separately scoped integrity phase before adding more composite keys.
