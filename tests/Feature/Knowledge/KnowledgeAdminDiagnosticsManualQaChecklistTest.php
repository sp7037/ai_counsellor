<?php

namespace Tests\Feature\Knowledge;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Manual QA checklist for P4D knowledge admin diagnostics (run in browser).
 *
 * @group manual
 */
class KnowledgeAdminDiagnosticsManualQaChecklistTest extends TestCase
{
    #[Group('manual')]
    public function test_manual_qa_checklist_documented(): void
    {
        $this->markTestSkipped('Manual QA — execute in browser against a staging tenant.');

        /*
         * 1. Open Knowledge → Inventory; confirm paginated list loads for tenant with mixed draft/published items.
         * 2. Filter inventory by site; verify global + selected site items only.
         * 3. Filter inventory by keyword, type, status, has_aliases, has_health_issues.
         * 4. Confirm inventory health warning badges on thin/missing-alias rows.
         * 5. Open Aliases; create alias with mixed case; confirm normalised preview updates live.
         * 6. Attempt duplicate alias for same canonical; confirm validation error.
         * 7. Create ambiguous alias mapping to second canonical; confirm warning banner.
         * 8. Disable alias; run widget query; confirm alias no longer resolves.
         * 9. Open Health; verify counts for missing aliases, thin answers, duplicates, ambiguous aliases.
         * 10. Confirm fee conflicts appear only for same entity, not across different courses.
         * 11. Open Unanswered; confirm fallback rows show visitor question without lead PII.
         * 12. Mark unanswered row reviewed; filter by review status.
         * 13. Create draft FAQ from unanswered row; confirm stays draft (not published).
         * 14. Open Search Debugger; run dry-run query; confirm alias resolution panel and zero DB writes message.
         * 15. Open Counsellor Settings; save valid contact channels; reload page and confirm persistence.
         * 16. Reject javascript: enquiry URL, invalid email, threshold 0/99, duplicate field_order, required+disabled field.
         * 17. Disable whatsapp channel; confirm public contact payload omits whatsapp in debugger fallback preview.
         * 18. Export CSV/JSON/ZIP; download succeeds; file under private path; no secrets in file.
         * 19. Staff user: can view inventory/health/unanswered/debugger; export download returns 403.
         * 20. Guest/unauthenticated: knowledge diagnostics routes redirect to login or 403.
         */
    }
}
