# P4F — Post-Deployment QA

Production: `https://ai.srworlds.in`  
Use an **incognito** browser for widget checks. Use fixture/admin accounts only.

---

## A. Application

- [ ] Homepage / login loads (no 500)
- [ ] Super-admin accessible
- [ ] Tenant-admin accessible
- [ ] `storage/` and `storage/logs` writable
- [ ] Scheduler behaviour unchanged (`schedule:run` cron still present)
- [ ] No unexpected queue failures in logs

---

## B. Migrations

- [ ] `migrate:status` shows four `2026_07_24_*` migrations **Ran**
- [ ] Table `knowledge_aliases` exists
- [ ] Columns: `conversations.metadata`, `tenant_settings.metadata`, `tenant_sites.metadata`
- [ ] `SHOW COLUMNS FROM widget_sessions LIKE 'expires_at'` — Extra has **no** `on update`

---

## C. Widget (incognito)

1. [ ] Hi  
2. [ ] Thank you  
3. [ ] Cms ed fee  
4. [ ] Mujhe CCH karna hai  
5. [ ] Kya fee hai? (contextual follow-up)  
6. [ ] Course fee + admission + city (multi-intent)  
7. [ ] Dhanbad availability  
8. [ ] Unknown abbreviation → clarification  
9. [ ] First fallback — not full contact dump  
10. [ ] Second / threshold fallback — human help when configured  
11. [ ] Human counsellor request  
12. [ ] Name capture  
13. [ ] Mobile capture (normalised; fee/year not mobile)  
14. [ ] Location capture with sensible provenance  
15. [ ] P3 minimise / reopen still works  
16. [ ] Expanded window still works  
17. [ ] Long answers wrap correctly  

**Second message in the same session must remain authenticated** (P4E session TTL fix).

---

## D. Lead dashboard

- [ ] One lead per conversation (no duplicates from progressive turns)
- [ ] Real name replaces placeholder
- [ ] Mobile saved
- [ ] Location provenance correct
- [ ] Course / entity interest saved when known
- [ ] No cross-tenant lead leakage (if second tenant available)
- [ ] Conversation history intact

---

## E. Knowledge administration

- [ ] Inventory opens  
- [ ] Alias management opens; create / disable works  
- [ ] Health report opens  
- [ ] Unanswered questions opens  
- [ ] Search Debugger dry-run (no lead/message/usage writes)  
- [ ] Export CSV / JSON / ZIP works; no secrets / other-tenant data  
- [ ] AI settings save; site override source labels correct  
- [ ] Unauthorised user denied  

---

## F. Tenant isolation

- [ ] Two tenants available? If **no**, mark cross-tenant QA as **incomplete**.  
- [ ] If yes: Tenant A cannot see Tenant B knowledge / aliases / exports / settings.

---

## Local packaging QA already completed (not production)

Automated on disposable SQLite/MariaDB before ZIP creation:

- Full suite: 667 tests / 664 passed / 3 skipped  
- MySQL focused: 53 passed / 251 assertions  
- Feature coverage for P4B/P4C/P4D behaviours  

**Visual layout** of tenant-admin pages was **not** browser-inspected in packaging; operator should spot-check mobile/desktop admin UI.
