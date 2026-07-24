# P4F — IRME Post-Deployment Configuration Checklist

Configure in the **tenant admin UI** after file deploy + migrate.  
Do **not** hard-code IRME values into source, migrations, or shared services.

Tenant: IRME (production tenant on `https://ai.srworlds.in`)

---

## A. Tenant contact settings (Knowledge → AI settings)

- [ ] Support email
- [ ] WhatsApp / contact number (valid phone)
- [ ] Enquiry URL (`https://` only — reject `javascript:` / `data:`)
- [ ] Contact-after-failures threshold (safe range 1–10)
- [ ] Enabled channels: email / WhatsApp / enquiry URL
- [ ] Human-help wording
- [ ] Confirm effective source labels (platform / tenant / site)

---

## B. Progressive lead qualification

- [ ] Progressive capture **enabled**
- [ ] Required fields (review): `full_name`, `mobile`
- [ ] Optional fields as needed
- [ ] Field order for operator review (suggestion only — configure in UI, do not bake into code):
  1. `full_name`
  2. `mobile`
  3. `location`
  4. `interested_entity`
  5. `preferred_contact_time`
- [ ] Re-ask interval
- [ ] Contact-ready definition
- [ ] Email required? (recommend off initially unless business requires)
- [ ] Preferred contact time required? (recommend off initially)

---

## C. Human-confirmed aliases (Knowledge → Aliases)

Do **not** auto-create guessed aliases. For each alias record:

| Alias text | Canonical / knowledge item | Site scope | Locale | Status | Ambiguity checked |
|------------|----------------------------|------------|--------|--------|-------------------|
| CMS ED | _(select item)_ | | | active | [ ] |
| CMS & ED | | | | active | [ ] |
| CMS-ED | | | | active | [ ] |
| CMSED | | | | active | [ ] |
| CCH | | | | active | [ ] |
| _(full verified course titles)_ | | | | | [ ] |
| _(real visitor spellings from Unanswered)_ | | | | | [ ] |

After create: test in **Search Debugger**. Disable any alias that causes wrong resolution.

---

## D. Course knowledge checklist (per active course)

- [ ] Canonical name
- [ ] Aliases
- [ ] Summary / overview
- [ ] Fee + fee components
- [ ] Eligibility
- [ ] Duration
- [ ] Admission process
- [ ] Documents
- [ ] Delivery mode
- [ ] Admission online? / Study online? (distinct facts)
- [ ] Practical / contact-session requirements
- [ ] Examination arrangements
- [ ] Verified physical locations
- [ ] Wording for unverified cities
- [ ] Certification
- [ ] Refund / cancellation terms
- [ ] Source + last verified date

Draft FAQs from Unanswered must stay **draft** until a human publishes.

---

## E. Search Debugger acceptance questions

For each question, record: resolved alias/entity, intents, evidence, missing facts, answer type, lead-capture preview.

1. Cms ed fee  
2. CMS & ED fee  
3. What is the CMS ED admission process?  
4. CMS ED course fee and admission process  
5. CMS ED fee and college address in Kakinada  
6. Mujhe CCH karna hai  
7. Kya fee hai?  
8. Dhanbad mai ye course hai kya?  
9. Dibrugarh hai?  
10. Fee, college place  
11. I want to talk to a counsellor  
12. _(unknown course abbreviation)_  

Do not paste unverified factual answers into the application.
