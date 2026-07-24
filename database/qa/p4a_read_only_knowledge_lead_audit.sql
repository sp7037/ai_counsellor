-- ============================================================================
-- P4A READ-ONLY KNOWLEDGE + LEAD-CAPTURE AUDIT
-- File: database/qa/p4a_read_only_knowledge_lead_audit.sql
--
-- SAFETY: This script contains SELECT statements and session-variable SET
-- statements ONLY. No INSERT / UPDATE / DELETE / REPLACE / ALTER / CREATE /
-- DROP / TRUNCATE / LOCK / CALL. Session variables (SET @x = ...) do not
-- modify any database object or row.
--
-- Schema names verified against migrations at commit 314624b:
--   knowledge_items(id, uuid, tenant_id, tenant_site_id, type, status, locale,
--     title, draft_title, draft_body, current_version_id, service_id,
--     course_id, institution_id, location_id, published_at, archived_at, ...)
--   knowledge_versions(id, uuid, tenant_id, knowledge_item_id, version_number,
--     title, body, content_checksum, published_at, ...)
--   documents(id, uuid, tenant_id, knowledge_item_id, display_name,
--     storage_path, mime_type, size_bytes, checksum, status, ...)
--   knowledge_fees(id, uuid, tenant_id, label, fee_type, amount_minor,
--     amount_max_minor, currency, service_id, course_id, institution_id,
--     knowledge_item_id, status, published_at, ...)
--   conversations(id, uuid, tenant_id, tenant_site_id, visitor_id, lead_id,
--     mode, status, channel, origin_domain, started_at, last_message_at, ...)
--   messages(id, uuid, tenant_id, conversation_id, role, body, metadata JSON,
--     created_at)
--   leads(id, uuid, tenant_id, tenant_site_id, conversation_id, source,
--     full_name, mobile, email, location, state, country, service_interest,
--     programme_interest, enquiry_summary, stage, metadata JSON, ...)
--   visitors(id, uuid, tenant_id, fingerprint_hash, first_seen_at, ...)
--   widget_sessions(id, uuid, tenant_id, tenant_site_id, conversation_id,
--     visitor_id, widget_key_id, origin_domain, ...)
--   conversation_handoffs(id, tenant_id, conversation_id, counsellor_id,
--     status, is_current, claimed_at, ...)
--   ai_runs(id, request_uuid, tenant_id, conversation_id, message_id,
--     provider, model, input/output/total_tokens, status, error_category, ...)
--
-- NOTE: There are NO chunk tables and NO embedding/vector tables in this
--   schema. Retrieval works directly on knowledge_versions.title/body via
--   LIKE. Sections referring to chunks/embeddings are therefore N/A.
--
-- USAGE (read-only session strongly recommended):
--   SET SESSION TRANSACTION READ ONLY;   -- optional extra guard
--   Set the two filters below, then run any/all sections.
-- ============================================================================

-- ---- Filters (adjust per run) ----------------------------------------------
-- Prefer the active IRME SaaS tenant (slug irme001 on the 2026-07-14 dump);
-- fall back to any IRME-named tenant if that slug is absent.
SET @tenant_id = (
  SELECT id FROM tenants
  WHERE slug IN ('irme001', 'irme', 'irme01') OR name LIKE '%IRME%'
  ORDER BY (status = 'active') DESC, id DESC
  LIMIT 1
);
SET @site_id   = NULL;  -- NULL = all sites of the tenant
SET @from_date = '2026-06-01';
SET @to_date   = '2026-12-31';

-- Sanity: show resolved tenant + sites
SELECT id, uuid, name, slug, status FROM tenants WHERE id = @tenant_id;
SELECT id, uuid, tenant_id, name, status FROM tenant_sites WHERE tenant_id = @tenant_id;

-- ============================================================================
-- SECTION A — KNOWLEDGE INVENTORY
-- ============================================================================

-- A1. Totals by tenant, site, type and status
SELECT ki.tenant_id, ki.tenant_site_id, ki.type, ki.status,
       COUNT(*) AS records,
       SUM(CASE WHEN ki.current_version_id IS NULL THEN 1 ELSE 0 END) AS missing_current_version,
       MIN(ki.updated_at) AS oldest_update, MAX(ki.updated_at) AS newest_update
FROM knowledge_items ki
WHERE ki.tenant_id = @tenant_id
  AND (@site_id IS NULL OR ki.tenant_site_id = @site_id OR ki.tenant_site_id IS NULL)
GROUP BY ki.tenant_id, ki.tenant_site_id, ki.type, ki.status
ORDER BY ki.type, ki.status;

-- A2. Full readable FAQ/knowledge inventory (question/title + answer/body)
SELECT ki.id, ki.uuid, ki.tenant_site_id, ki.type, ki.status, ki.locale,
       kv.version_number, kv.title AS question_title,
       kv.body AS answer_body,
       ki.published_at, ki.archived_at, ki.updated_at
FROM knowledge_items ki
LEFT JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
  AND (@site_id IS NULL OR ki.tenant_site_id = @site_id OR ki.tenant_site_id IS NULL)
ORDER BY ki.type, kv.title;

-- A3. Records EXCLUDED from retrieval (why a record can never be found):
--     search requires status='published' AND current_version_id NOT NULL
SELECT ki.id, ki.uuid, ki.status, ki.title,
       CASE
         WHEN ki.status <> 'published' THEN CONCAT('status=', ki.status)
         WHEN ki.current_version_id IS NULL THEN 'no current_version'
         ELSE 'searchable'
       END AS searchability
FROM knowledge_items ki
WHERE ki.tenant_id = @tenant_id
  AND (ki.status <> 'published' OR ki.current_version_id IS NULL);

-- A4. Records with empty/missing title or body
SELECT ki.id, ki.uuid, ki.status, kv.title, CHAR_LENGTH(kv.body) AS body_len
FROM knowledge_items ki
LEFT JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
  AND (kv.id IS NULL OR TRIM(kv.title) = '' OR TRIM(COALESCE(kv.body, '')) = ''
       OR CHAR_LENGTH(kv.body) < 20);

-- A5. Ownership anomalies (missing tenant / site pointing at another tenant)
SELECT ki.id, ki.uuid, ki.tenant_id, ki.tenant_site_id, ts.tenant_id AS site_owner_tenant
FROM knowledge_items ki
LEFT JOIN tenant_sites ts ON ts.id = ki.tenant_site_id
WHERE ki.tenant_site_id IS NOT NULL AND (ts.id IS NULL OR ts.tenant_id <> ki.tenant_id);

-- A6. Document/source inventory (uploaded files linked to knowledge)
SELECT d.id, d.uuid, d.display_name, d.mime_type, d.size_bytes, d.status,
       d.knowledge_item_id, ki.title AS linked_item, d.created_at
FROM documents d
LEFT JOIN knowledge_items ki ON ki.id = d.knowledge_item_id
WHERE d.tenant_id = @tenant_id
ORDER BY d.created_at DESC;

-- A7. Published fee records (structured fee table — separate from FAQ text)
SELECT kf.id, kf.uuid, kf.label, kf.fee_type, kf.amount_minor/100 AS amount,
       kf.amount_max_minor/100 AS amount_max, kf.currency, kf.status,
       kf.course_id, c.name AS course_name, kf.knowledge_item_id,
       kf.effective_from, kf.effective_until, kf.published_at
FROM knowledge_fees kf
LEFT JOIN courses c ON c.id = kf.course_id
WHERE kf.tenant_id = @tenant_id
ORDER BY kf.label;

-- A8. Import history (source metadata)
SELECT id, uuid, status, original_filename, total_rows, imported_rows,
       failed_rows, created_at
FROM knowledge_imports
WHERE tenant_id = @tenant_id
ORDER BY created_at DESC;

-- ============================================================================
-- SECTION B — DUPLICATES AND CONFLICTS
-- ============================================================================

-- B1. Exact duplicate titles among published items
SELECT LOWER(TRIM(kv.title)) AS normalized_title, COUNT(*) AS copies,
       GROUP_CONCAT(ki.id ORDER BY ki.id) AS item_ids
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id AND ki.status = 'published'
GROUP BY LOWER(TRIM(kv.title))
HAVING COUNT(*) > 1;

-- B2. Normalised near-duplicate titles (punctuation/whitespace collapsed)
SELECT REGEXP_REPLACE(LOWER(kv.title), '[^a-z0-9]+', ' ') AS norm, COUNT(*) AS copies,
       GROUP_CONCAT(ki.id ORDER BY ki.id) AS item_ids,
       GROUP_CONCAT(kv.title ORDER BY ki.id SEPARATOR ' || ') AS titles
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id AND ki.status = 'published'
GROUP BY norm
HAVING COUNT(*) > 1;

-- B3. Identical bodies under different items (checksum match)
SELECT kv.content_checksum, COUNT(DISTINCT ki.id) AS item_count,
       GROUP_CONCAT(DISTINCT ki.id) AS item_ids
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
GROUP BY kv.content_checksum
HAVING COUNT(DISTINCT ki.id) > 1;

-- B4. Same course, conflicting published facts (fee/duration/eligibility text)
--     Items linked to the same course whose bodies both mention fees.
SELECT ki.course_id, c.name AS course, ki.id, kv.title,
       SUBSTRING(kv.body, 1, 300) AS body_start
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
LEFT JOIN courses c ON c.id = ki.course_id
WHERE ki.tenant_id = @tenant_id AND ki.status = 'published'
  AND ki.course_id IS NOT NULL
  AND (kv.body REGEXP '[Ff]ee|INR|₹|[Dd]uration|[Ee]ligib')
ORDER BY ki.course_id, ki.id;

-- B5. Conflicting structured fees for the same course
SELECT kf.course_id, c.name, COUNT(*) AS fee_rows,
       GROUP_CONCAT(CONCAT(kf.label, '=', kf.amount_minor/100, kf.currency)
                    ORDER BY kf.id SEPARATOR ' | ') AS fees
FROM knowledge_fees kf
LEFT JOIN courses c ON c.id = kf.course_id
WHERE kf.tenant_id = @tenant_id AND kf.status = 'published' AND kf.course_id IS NOT NULL
GROUP BY kf.course_id, c.name
HAVING COUNT(*) > 1;

-- B6. Orphaned versions (version rows whose parent item is missing/mismatched)
SELECT kv.id, kv.knowledge_item_id, kv.tenant_id, ki.tenant_id AS item_tenant
FROM knowledge_versions kv
LEFT JOIN knowledge_items ki ON ki.id = kv.knowledge_item_id
WHERE kv.tenant_id = @tenant_id AND (ki.id IS NULL OR ki.tenant_id <> kv.tenant_id);

-- B7. Cross-tenant anomaly scan (any table row whose site belongs elsewhere)
SELECT 'conversations' AS tbl, cv.id FROM conversations cv
  LEFT JOIN tenant_sites ts ON ts.id = cv.tenant_site_id
  WHERE cv.tenant_id = @tenant_id AND cv.tenant_site_id IS NOT NULL AND ts.tenant_id <> cv.tenant_id
UNION ALL
SELECT 'leads', l.id FROM leads l
  LEFT JOIN tenant_sites ts ON ts.id = l.tenant_site_id
  WHERE l.tenant_id = @tenant_id AND l.tenant_site_id IS NOT NULL AND ts.tenant_id <> l.tenant_id
UNION ALL
SELECT 'knowledge_items', ki.id FROM knowledge_items ki
  LEFT JOIN tenant_sites ts ON ts.id = ki.tenant_site_id
  WHERE ki.tenant_id = @tenant_id AND ki.tenant_site_id IS NOT NULL AND ts.tenant_id <> ki.tenant_id;

-- ============================================================================
-- SECTION C — SEARCHABILITY CHECKS
-- The engine (PublishedKnowledgeSearchService) requires EVERY search token to
-- appear (LIKE) in title or body of ONE published version. These queries show
-- what token-level content actually exists.
-- ============================================================================

-- C1. CMS ED fee content — is it present and published?
SELECT ki.id, ki.status, kv.title, SUBSTRING(kv.body, 1, 400) AS body_start
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
  AND (kv.title LIKE '%cms%ed%' OR kv.body LIKE '%cms%ed%' OR kv.title LIKE '%cmsed%' OR kv.body LIKE '%cmsed%')
  AND (kv.title LIKE '%fee%' OR kv.body LIKE '%fee%' OR kv.body LIKE '%21,500%' OR kv.body LIKE '%21500%' OR kv.body LIKE '%70,000%' OR kv.body LIKE '%70000%');

-- C2. All stored spellings/aliases of CMS ED across published content
SELECT ki.id, ki.status, kv.title,
       (kv.title LIKE '%cms ed%' OR kv.body LIKE '%cms ed%')   AS has_cms_space_ed,
       (kv.title LIKE '%cms-ed%' OR kv.body LIKE '%cms-ed%')   AS has_cms_dash_ed,
       (kv.title LIKE '%cmsed%'  OR kv.body LIKE '%cmsed%')    AS has_cmsed
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
  AND (kv.title LIKE '%cms%' OR kv.body LIKE '%cms%');

-- C3. Does CCH exist at all? (course table + knowledge text)
SELECT 'courses' AS source, id, name AS title, NULL AS body_start
FROM courses WHERE tenant_id = @tenant_id AND (name LIKE '%cch%' OR name LIKE '%holistic%')
UNION ALL
SELECT 'knowledge', ki.id, kv.title, SUBSTRING(kv.body, 1, 200)
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id AND (kv.title LIKE '%cch%' OR kv.body LIKE '%cch%');

-- C4. Content mentioning fee / admission / location / centre / college /
--     online / Dhanbad / Dibrugarh / Kakinada
SELECT ki.id, ki.status, kv.title,
       (kv.body LIKE '%fee%' OR kv.title LIKE '%fee%')                 AS mentions_fee,
       (kv.body LIKE '%admission%' OR kv.title LIKE '%admission%')     AS mentions_admission,
       (kv.body LIKE '%location%' OR kv.body LIKE '%address%')         AS mentions_location,
       (kv.body LIKE '%centre%' OR kv.body LIKE '%center%')            AS mentions_centre,
       (kv.body LIKE '%college%')                                      AS mentions_college,
       (kv.body LIKE '%online%')                                       AS mentions_online,
       (kv.body LIKE '%dhanbad%')                                      AS mentions_dhanbad,
       (kv.body LIKE '%dibrugarh%')                                    AS mentions_dibrugarh,
       (kv.body LIKE '%kakinada%')                                     AS mentions_kakinada
FROM knowledge_items ki
JOIN knowledge_versions kv ON kv.id = ki.current_version_id
WHERE ki.tenant_id = @tenant_id
  AND (kv.body REGEXP 'fee|admission|location|address|centre|center|college|online|dhanbad|dibrugarh|kakinada'
       OR kv.title REGEXP 'fee|admission|location|address|centre|center|college|online|dhanbad|dibrugarh|kakinada');

-- C5. Full-text index availability (expected: none — engine uses LIKE only)
SELECT TABLE_NAME, INDEX_NAME, INDEX_TYPE, GROUP_CONCAT(COLUMN_NAME) AS cols
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('knowledge_items', 'knowledge_versions')
GROUP BY TABLE_NAME, INDEX_NAME, INDEX_TYPE;

-- ============================================================================
-- SECTION D — CONVERSATION / FALLBACK ANALYSIS
-- Fallback markers written by ConversationService:
--   messages.metadata->>'$.type' IN ('knowledge_fallback','provider_unavailable')
--   plus AI-authored fallbacks containing 'do not have verified details'
-- ============================================================================

-- D1. Recent visitor questions with the assistant response that followed
SELECT m.conversation_id, m.id AS visitor_msg_id, m.body AS visitor_question,
       (SELECT m2.body FROM messages m2
         WHERE m2.conversation_id = m.conversation_id AND m2.id > m.id
           AND m2.role IN ('assistant','system') ORDER BY m2.id LIMIT 1) AS assistant_reply,
       m.created_at
FROM messages m
JOIN conversations cv ON cv.id = m.conversation_id
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND (@site_id IS NULL OR cv.tenant_site_id = @site_id)
  AND m.created_at BETWEEN @from_date AND @to_date
ORDER BY m.id DESC
LIMIT 200;

-- D2. Conversations whose FIRST assistant response was a generic fallback
SELECT cv.id, cv.uuid, cv.started_at, fa.body AS first_assistant_reply,
       JSON_UNQUOTE(JSON_EXTRACT(fa.metadata, '$.type')) AS reply_type
FROM conversations cv
JOIN messages fa ON fa.id = (
    SELECT MIN(m.id) FROM messages m
    WHERE m.conversation_id = cv.id AND m.role = 'assistant'
)
WHERE cv.tenant_id = @tenant_id
  AND (@site_id IS NULL OR cv.tenant_site_id = @site_id)
  AND (JSON_UNQUOTE(JSON_EXTRACT(fa.metadata, '$.type')) IN ('knowledge_fallback','provider_unavailable')
       OR fa.body LIKE '%do not have verified details%'
       OR fa.body LIKE '%temporarily unavailable%');

-- D3. Fallback count by normalised visitor question
SELECT LOWER(TRIM(m.body)) AS normalized_question, COUNT(*) AS fallback_count
FROM messages m
JOIN messages r ON r.conversation_id = m.conversation_id
  AND r.id = (SELECT MIN(m2.id) FROM messages m2
              WHERE m2.conversation_id = m.conversation_id AND m2.id > m.id
                AND m2.role IN ('assistant','system'))
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND (JSON_UNQUOTE(JSON_EXTRACT(r.metadata, '$.type')) IN ('knowledge_fallback','provider_unavailable')
       OR r.body LIKE '%do not have verified details%')
GROUP BY LOWER(TRIM(m.body))
ORDER BY fallback_count DESC, normalized_question
LIMIT 100;

-- D4. Visitor questions that mention course/fee/city/admission concepts
SELECT m.id, m.conversation_id, m.body, m.created_at
FROM messages m
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND m.body REGEXP 'fee|fees|admission|eligib|document|duration|course|college|centre|center|city|address|kaha|kahan|kya|kitna|kitni|h\\b|hai'
  AND m.created_at BETWEEN @from_date AND @to_date
ORDER BY m.id DESC
LIMIT 200;

-- D5. Follow-up failures: short visitor messages (<= 25 chars) answered with a
--     fallback while an EARLIER message in the same conversation named a course
SELECT m.conversation_id, m.id, m.body AS short_followup,
       r.body AS reply,
       (SELECT GROUP_CONCAT(SUBSTRING(prev.body,1,60) SEPARATOR ' || ')
        FROM messages prev
        WHERE prev.conversation_id = m.conversation_id AND prev.id < m.id
          AND prev.role = 'visitor'
          AND prev.body REGEXP 'cms|cch|mbbs|bnys|dnys|course') AS earlier_course_mentions
FROM messages m
JOIN messages r ON r.conversation_id = m.conversation_id
  AND r.id = (SELECT MIN(m2.id) FROM messages m2
              WHERE m2.conversation_id = m.conversation_id AND m2.id > m.id
                AND m2.role IN ('assistant','system'))
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND CHAR_LENGTH(m.body) <= 25
  AND (JSON_UNQUOTE(JSON_EXTRACT(r.metadata, '$.type')) IN ('knowledge_fallback','provider_unavailable')
       OR r.body LIKE '%do not have verified details%')
HAVING earlier_course_mentions IS NOT NULL;

-- D6. Repeated unanswered questions (same question, >1 conversation, fallback)
SELECT LOWER(TRIM(m.body)) AS question, COUNT(DISTINCT m.conversation_id) AS conversations
FROM messages m
JOIN messages r ON r.conversation_id = m.conversation_id
  AND r.id = (SELECT MIN(m2.id) FROM messages m2
              WHERE m2.conversation_id = m.conversation_id AND m2.id > m.id
                AND m2.role IN ('assistant','system'))
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND (r.body LIKE '%do not have verified details%'
       OR JSON_UNQUOTE(JSON_EXTRACT(r.metadata, '$.type')) IN ('knowledge_fallback','provider_unavailable'))
GROUP BY LOWER(TRIM(m.body))
HAVING COUNT(DISTINCT m.conversation_id) > 1
ORDER BY conversations DESC;

-- D7. "Fallback despite likely matching knowledge": fallback replies where at
--     least one published item shares a >=4-char token with the question.
--     (Heuristic — final confirmation needs the engine's token rules.)
SELECT m.id, m.body AS question, r.body AS fallback_reply,
       (SELECT COUNT(*) FROM knowledge_items ki
         JOIN knowledge_versions kv ON kv.id = ki.current_version_id
         WHERE ki.tenant_id = @tenant_id AND ki.status = 'published'
           AND (kv.body LIKE CONCAT('%', SUBSTRING_INDEX(LOWER(TRIM(m.body)), ' ', 1), '%')
                OR kv.title LIKE CONCAT('%', SUBSTRING_INDEX(LOWER(TRIM(m.body)), ' ', 1), '%'))
       ) AS items_matching_first_token
FROM messages m
JOIN messages r ON r.conversation_id = m.conversation_id
  AND r.id = (SELECT MIN(m2.id) FROM messages m2
              WHERE m2.conversation_id = m.conversation_id AND m2.id > m.id
                AND m2.role IN ('assistant','system'))
WHERE m.tenant_id = @tenant_id AND m.role = 'visitor'
  AND CHAR_LENGTH(TRIM(m.body)) >= 4
  AND (r.body LIKE '%do not have verified details%'
       OR JSON_UNQUOTE(JSON_EXTRACT(r.metadata, '$.type')) IN ('knowledge_fallback','provider_unavailable'))
HAVING items_matching_first_token > 0
LIMIT 100;

-- D8. AI run health for the window (failures force the static fallback path)
SELECT ar.status, ar.error_category, COUNT(*) AS runs,
       AVG(ar.latency_ms) AS avg_latency_ms
FROM ai_runs ar
WHERE ar.tenant_id = @tenant_id
  AND ar.created_at BETWEEN @from_date AND @to_date
GROUP BY ar.status, ar.error_category;

-- ============================================================================
-- SECTION E — LEAD QUALIFICATION ANALYSIS
-- ============================================================================

-- E1. Conversations and their lead linkage
SELECT cv.tenant_site_id,
       COUNT(*)                                            AS conversations,
       SUM(CASE WHEN cv.lead_id IS NOT NULL THEN 1 END)    AS with_lead,
       SUM(CASE WHEN cv.lead_id IS NULL THEN 1 END)        AS without_lead
FROM conversations cv
WHERE cv.tenant_id = @tenant_id
  AND cv.started_at BETWEEN @from_date AND @to_date
GROUP BY cv.tenant_site_id;

-- E2. Lead field completeness ('Visitor'/'Unknown' are placeholder names
--     written by LeadNameGuard/LeadCreationService, i.e. NOT captured)
SELECT COUNT(*) AS total_leads,
       SUM(CASE WHEN full_name IN ('Visitor','Unknown') OR TRIM(COALESCE(full_name,'')) = '' THEN 1 END) AS name_missing,
       SUM(CASE WHEN mobile IS NULL OR TRIM(mobile) = '' THEN 1 END)        AS mobile_missing,
       SUM(CASE WHEN email IS NULL OR TRIM(email) = '' THEN 1 END)          AS email_missing,
       SUM(CASE WHEN COALESCE(location,'') = '' AND COALESCE(state,'') = '' THEN 1 END) AS location_missing,
       SUM(CASE WHEN COALESCE(programme_interest,'') = '' AND COALESCE(service_interest,'') = '' THEN 1 END) AS course_missing,
       SUM(CASE WHEN COALESCE(source,'') = '' THEN 1 END)                   AS source_missing
FROM leads
WHERE tenant_id = @tenant_id
  AND created_at BETWEEN @from_date AND @to_date;

-- E3. Per-lead gap detail (masked: shows presence, not values)
SELECT l.id, l.public_reference, l.stage, l.source,
       (l.full_name NOT IN ('Visitor','Unknown') AND TRIM(COALESCE(l.full_name,'')) <> '') AS has_name,
       (l.mobile IS NOT NULL AND l.mobile <> '')   AS has_mobile,
       (l.email IS NOT NULL AND l.email <> '')     AS has_email,
       (COALESCE(l.location, l.state, '') <> '')   AS has_location,
       (COALESCE(l.programme_interest, l.service_interest, '') <> '') AS has_course,
       l.conversation_id, l.created_at
FROM leads l
WHERE l.tenant_id = @tenant_id
  AND l.created_at BETWEEN @from_date AND @to_date
ORDER BY l.created_at DESC;

-- E4. Visitor messages BEFORE lead creation (how late is capture?)
SELECT l.id AS lead_id,
       (SELECT COUNT(*) FROM messages m
         WHERE m.conversation_id = l.conversation_id
           AND m.role = 'visitor' AND m.created_at <= l.created_at) AS visitor_msgs_before_lead
FROM leads l
WHERE l.tenant_id = @tenant_id AND l.conversation_id IS NOT NULL
  AND l.created_at BETWEEN @from_date AND @to_date;

-- E5. Did the assistant ever ask for name/mobile in lead conversations?
SELECT l.id AS lead_id, l.conversation_id,
       EXISTS(SELECT 1 FROM messages m
         WHERE m.conversation_id = l.conversation_id AND m.role IN ('assistant','system')
           AND (m.body LIKE '%your name%' OR m.body LIKE '%mobile number%')) AS asked_name_or_mobile,
       JSON_EXTRACT(l.metadata, '$.contact_asked_fields')   AS contact_asked_fields,
       JSON_EXTRACT(l.metadata, '$.counselling_asked_fields') AS counselling_asked_fields
FROM leads l
WHERE l.tenant_id = @tenant_id AND l.conversation_id IS NOT NULL
  AND l.created_at BETWEEN @from_date AND @to_date;

-- E6. Visitor supplied a phone/email in chat but the lead has none
SELECT l.id AS lead_id, l.conversation_id,
       (l.mobile IS NULL OR l.mobile = '') AS lead_mobile_missing,
       (SELECT COUNT(*) FROM messages m
         WHERE m.conversation_id = l.conversation_id AND m.role = 'visitor'
           AND REPLACE(REPLACE(m.body,' ',''),'-','') REGEXP '(\\+91|91)?[6-9][0-9]{9}') AS visitor_msgs_with_phone,
       (SELECT COUNT(*) FROM messages m
         WHERE m.conversation_id = l.conversation_id AND m.role = 'visitor'
           AND m.body REGEXP '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+') AS visitor_msgs_with_email
FROM leads l
WHERE l.tenant_id = @tenant_id AND l.conversation_id IS NOT NULL
HAVING (lead_mobile_missing AND visitor_msgs_with_phone > 0)
    OR ((l.email IS NULL OR l.email = '') AND visitor_msgs_with_email > 0);

-- E7. Duplicate leads by phone / by conversation
SELECT mobile, COUNT(*) AS leads_with_same_mobile, GROUP_CONCAT(id) AS lead_ids
FROM leads
WHERE tenant_id = @tenant_id AND mobile IS NOT NULL AND mobile <> ''
GROUP BY mobile HAVING COUNT(*) > 1;

SELECT conversation_id, COUNT(*) AS leads_in_conversation, GROUP_CONCAT(id) AS lead_ids
FROM leads
WHERE tenant_id = @tenant_id AND conversation_id IS NOT NULL
GROUP BY conversation_id HAVING COUNT(*) > 1;

-- E8. Tenant/site consistency between lead and its conversation
SELECT l.id, l.tenant_site_id AS lead_site, cv.tenant_site_id AS conversation_site
FROM leads l
JOIN conversations cv ON cv.id = l.conversation_id
WHERE l.tenant_id = @tenant_id
  AND COALESCE(l.tenant_site_id, -1) <> COALESCE(cv.tenant_site_id, -1);

-- ============================================================================
-- END OF SCRIPT — SELECT-only. Safe to run on a read-only session.
-- ============================================================================
