# P4F — Rollback Plan

File rollback and database rollback are **separate**. Prefer restoring backups over speculative `migrate:rollback` on production.

---

## A. File rollback

1. Put the site in maintenance if still serving broken code:  
   `/opt/cpanel/ea-php83/root/usr/bin/php artisan down`
2. Restore the **complete pre-release application file backup** over `/home2/irmein/ai.srworlds.in`.
3. Confirm `.env` is the production file (restore from backup if replaced).
4. Clear caches:
   ```text
   /opt/cpanel/ea-php83/root/usr/bin/php artisan optimize:clear
   ```
5. `artisan up` when files are consistent.

---

## B. Database rollback

**Preferred:** restore the **pre-release database dump**.

Do **not** blindly run `php artisan migrate:rollback` on production:

- Laravel rolls back by **batch**, which may include unrelated migrations if they share a batch.
- Path-based rollback support varies; it is easy to drop the wrong objects under pressure.

If a targeted rollback is absolutely required and the four P4 migrations are alone in the latest batch, verify with `migrate:status` first, then only proceed with a fresh DB backup taken **immediately before** rollback. Even then, backup restore is safer.

Effects of rolling back P4 migrations:

| Migration | Effect of down |
|-----------|----------------|
| aliases table | drops `knowledge_aliases` (admin-created aliases lost) |
| conversations.metadata | drops column (knowledge context JSON lost; rows remain) |
| settings/sites metadata | drops columns (counsellor settings overrides lost; rows remain) |
| expires_at fix | restores harmful `ON UPDATE` behaviour |

---

## C. Emergency recovery checklist

- [ ] Restore `.env` from backup if needed  
- [ ] `optimize:clear` (and rebuild caches only after stability)  
- [ ] Remove release guard flags if they block a re-attempt:  
  `storage/app/p4f_release_complete.flag`, `p4f_migrate_complete.flag`, `p4f_cache_complete.flag`  
- [ ] `artisan up`  
- [ ] Review `storage/logs/p4f-release.log` and Laravel logs  
- [ ] **Delete all temporary P4F cron jobs**  

---

## D. Data created after deployment

Restoring an older database backup **removes**:

- leads / conversations / messages created after the backup timestamp  
- aliases and counsellor settings saved after deploy  
- any admin knowledge edits after the backup  

Coordinate with the business owner before a DB restore if live counselling traffic already occurred.
