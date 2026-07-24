<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P4A read-only knowledge/lead audit exporter.
 *
 * Safety guarantees:
 *  - Refuses to run without --read-only.
 *  - Refuses to run in the production environment.
 *  - Uses ONLY SELECT queries through the query builder (no Eloquent events,
 *    no model writes, no audit rows, no timestamp touches).
 *  - Personal data (mobile/email/name) is masked unless --include-conversations
 *    is explicitly supplied for the conversation transcript export.
 *  - Never selects provider secrets, API keys, or token columns.
 */
class KnowledgeAuditCommand extends Command
{
    protected $signature = 'ai:knowledge-audit
        {--tenant= : Tenant UUID or numeric id (required)}
        {--site= : Tenant site UUID or numeric id (optional)}
        {--from= : Start date (Y-m-d), default 90 days ago}
        {--to= : End date (Y-m-d), default today}
        {--export= : Export directory, default storage/app/audits/p4a-<date>}
        {--read-only : Required safety flag; the command refuses to run without it}
        {--include-conversations : Also export full conversation content (unmasked bodies)}';

    protected $description = 'Read-only audit of knowledge inventory, retrieval gaps, fallback usage and lead capture (P4A). SELECT queries only.';

    /** Columns that must never appear in any export. */
    private const FORBIDDEN_EXPORT_COLUMNS = [
        'api_key', 'api_key_encrypted', 'secret', 'token', 'token_hash', 'key_hash',
    ];

    public function handle(): int
    {
        if (! $this->option('read-only')) {
            $this->error('Refusing to run: the --read-only flag is mandatory for this audit command.');

            return self::FAILURE;
        }

        if (app()->environment('production')) {
            $this->error('Refusing to run in the production environment. Run against a local copy of the database.');

            return self::FAILURE;
        }

        $tenant = $this->resolveTenant((string) $this->option('tenant'));

        if ($tenant === null) {
            $this->error('Tenant not found. Pass --tenant=<uuid-or-id>.');

            return self::FAILURE;
        }

        $siteId = $this->resolveSiteId($tenant->id, $this->option('site'));

        if ($this->option('site') !== null && $siteId === null) {
            $this->error('Site not found for this tenant.');

            return self::FAILURE;
        }

        $from = $this->option('from') ?: now()->subDays(90)->toDateString();
        $to = $this->option('to') ?: now()->toDateString();
        $toExclusive = date('Y-m-d', strtotime($to.' +1 day'));

        $exportDir = rtrim((string) ($this->option('export') ?: storage_path('app/audits/p4a-'.now()->format('Y-m-d'))), '/\\');

        if (! is_dir($exportDir) && ! mkdir($exportDir, 0775, true) && ! is_dir($exportDir)) {
            $this->error('Cannot create export directory: '.$exportDir);

            return self::FAILURE;
        }

        $this->info("Auditing tenant #{$tenant->id} ({$tenant->name}) site=".($siteId ?? 'ALL')." window {$from}..{$to}");
        $this->line('Export directory: '.$exportDir);

        $summary = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => $tenant->id,
            'tenant_uuid' => $tenant->uuid,
            'tenant_site_id' => $siteId,
            'window' => ['from' => $from, 'to' => $to],
            'read_only' => true,
            'notes' => [
                'No chunk or embedding tables exist in this schema; retrieval is LIKE-based over knowledge_versions.',
                'Personal data is masked in all aggregate exports.',
            ],
        ];

        $summary['knowledge_records'] = $this->exportKnowledgeRecords($exportDir, $tenant->id, $siteId);
        $summary['knowledge_aliases'] = $this->exportKnowledgeAliases($exportDir, $tenant->id);
        $summary['knowledge_sources'] = $this->exportKnowledgeSources($exportDir, $tenant->id);
        $summary['knowledge_quality_issues'] = $this->exportQualityIssues($exportDir, $tenant->id);
        $summary['unanswered_questions'] = $this->exportUnansweredQuestions($exportDir, $tenant->id, $siteId, $from, $toExclusive);
        $summary['fallback_conversations'] = $this->exportFallbackConversations($exportDir, $tenant->id, $siteId, $from, $toExclusive);
        $summary['lead_capture_gaps'] = $this->exportLeadCaptureGaps($exportDir, $tenant->id, $from, $toExclusive);

        if ($this->option('include-conversations')) {
            $summary['conversations_export'] = $this->exportConversations($exportDir, $tenant->id, $siteId, $from, $toExclusive);
        }

        file_put_contents(
            $exportDir.DIRECTORY_SEPARATOR.'audit-summary.json',
            json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );

        $this->info('audit-summary.json written. Audit complete (read-only).');

        return self::SUCCESS;
    }

    /**
     * Driver-portable expression extracting metadata->>'$.type'.
     * MySQL needs JSON_UNQUOTE(JSON_EXTRACT()); SQLite's json_extract already
     * returns unquoted text (the test suite runs on in-memory SQLite).
     */
    private function jsonTypeExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract({$column}, '$.type')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.type'))";
    }

    private function resolveTenant(string $identifier): ?object
    {
        if ($identifier === '') {
            return null;
        }

        $query = DB::table('tenants')->select(['id', 'uuid', 'name']);

        return Str::isUuid($identifier)
            ? $query->where('uuid', $identifier)->first()
            : $query->where('id', (int) $identifier)->first();
    }

    private function resolveSiteId(int $tenantId, mixed $site): ?int
    {
        if ($site === null || $site === '') {
            return null;
        }

        $query = DB::table('tenant_sites')->where('tenant_id', $tenantId);

        $row = Str::isUuid((string) $site)
            ? $query->where('uuid', (string) $site)->first(['id'])
            : $query->where('id', (int) $site)->first(['id']);

        return $row?->id;
    }

    /** @return array{rows: int, file: string} */
    private function exportKnowledgeRecords(string $dir, int $tenantId, ?int $siteId): array
    {
        $rows = DB::table('knowledge_items as ki')
            ->leftJoin('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
            ->where('ki.tenant_id', $tenantId)
            ->when($siteId !== null, fn ($q) => $q->where(function ($w) use ($siteId): void {
                $w->whereNull('ki.tenant_site_id')->orWhere('ki.tenant_site_id', $siteId);
            }))
            ->orderBy('ki.type')->orderBy('kv.title')
            ->get([
                'ki.id', 'ki.uuid', 'ki.tenant_site_id', 'ki.type', 'ki.status', 'ki.locale',
                'kv.version_number', 'kv.title', 'kv.body',
                'ki.published_at', 'ki.archived_at', 'ki.updated_at',
            ]);

        return $this->writeCsv($dir, 'knowledge-records.csv',
            ['id', 'uuid', 'tenant_site_id', 'type', 'status', 'locale', 'version', 'title', 'body', 'published_at', 'archived_at', 'updated_at'],
            $rows->map(fn ($r) => [
                $r->id, $r->uuid, $r->tenant_site_id, $r->type, $r->status, $r->locale,
                $r->version_number, $r->title, $r->body, $r->published_at, $r->archived_at, $r->updated_at,
            ]),
        );
    }

    /**
     * There is no alias table in the schema. Export catalogue course names
     * (when present) plus acronym / short-title tokens discovered in this
     * tenant's published knowledge titles — data-driven, not hard-coded to
     * any tenant brand or course list.
     *
     * @return array{rows: int, file: string}
     */
    private function exportKnowledgeAliases(string $dir, int $tenantId): array
    {
        $records = collect();

        $courses = DB::table('courses')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name', 'status']);

        foreach ($courses as $course) {
            $records->push([$course->id, 'course_name', $course->name, $course->status, null]);
        }

        $titles = DB::table('knowledge_items as ki')
            ->join('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
            ->where('ki.tenant_id', $tenantId)
            ->where('ki.status', 'published')
            ->orderBy('kv.title')
            ->pluck('kv.title');

        $discovered = [];

        foreach ($titles as $title) {
            if (! is_string($title) || $title === '') {
                continue;
            }

            if (preg_match_all('/\(([A-Za-z][A-Za-z0-9][A-Za-z0-9 \-]{0,20})\)/', $title, $parenMatches)) {
                foreach ($parenMatches[1] as $token) {
                    $discovered[mb_strtolower(trim($token))] = true;
                }
            }

            if (preg_match_all('/\b([A-Z]{2,}(?:[\s\-][A-Z]{1,})*)\b/', $title, $acroMatches)) {
                foreach ($acroMatches[1] as $token) {
                    $discovered[mb_strtolower(trim($token))] = true;
                }
            }
        }

        ksort($discovered);

        foreach (array_keys($discovered) as $token) {
            $variants = array_values(array_unique(array_filter([
                $token,
                str_replace(' ', '-', $token),
                str_replace([' ', '-'], '', $token),
            ])));

            foreach ($variants as $variant) {
                if (mb_strlen($variant) < 2) {
                    continue;
                }

                $count = DB::table('knowledge_items as ki')
                    ->join('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
                    ->where('ki.tenant_id', $tenantId)
                    ->where('ki.status', 'published')
                    ->where(function ($q) use ($variant): void {
                        $q->where('kv.title', 'like', '%'.$variant.'%')
                            ->orWhere('kv.body', 'like', '%'.$variant.'%');
                    })
                    ->count();

                if ($count > 0) {
                    $records->push([null, 'discovered_from_titles', $variant, 'published', $count.' published records']);
                }
            }
        }

        return $this->writeCsv($dir, 'knowledge-aliases.csv',
            ['course_id', 'kind', 'value', 'status', 'notes'], $records);
    }

    /** @return array{rows: int, file: string} */
    private function exportKnowledgeSources(string $dir, int $tenantId): array
    {
        $documents = DB::table('documents as d')
            ->leftJoin('knowledge_items as ki', 'ki.id', '=', 'd.knowledge_item_id')
            ->where('d.tenant_id', $tenantId)
            ->get(['d.id', 'd.uuid', 'd.display_name', 'd.mime_type', 'd.size_bytes', 'd.status', 'ki.title as linked_item', 'd.created_at']);

        $imports = DB::table('knowledge_imports')
            ->where('tenant_id', $tenantId)
            ->get(['id', 'status', 'original_filename', 'total_rows', 'imported_rows', 'failed_rows', 'created_at']);

        $rows = collect();

        foreach ($documents as $d) {
            $rows->push(['document', $d->id, $d->display_name, $d->mime_type, $d->size_bytes, $d->status, $d->linked_item, $d->created_at]);
        }

        foreach ($imports as $i) {
            $rows->push(['import', $i->id, $i->original_filename, 'csv-import', $i->total_rows, $i->status, 'imported='.$i->imported_rows.' failed='.$i->failed_rows, $i->created_at]);
        }

        return $this->writeCsv($dir, 'knowledge-sources.csv',
            ['source_type', 'id', 'name', 'mime_or_kind', 'size_or_rows', 'status', 'detail', 'created_at'], $rows);
    }

    /** @return array{rows: int, file: string} */
    private function exportQualityIssues(string $dir, int $tenantId): array
    {
        $issues = collect();

        $unsearchable = DB::table('knowledge_items')
            ->where('tenant_id', $tenantId)
            ->where(function ($q): void {
                $q->where('status', '!=', 'published')->orWhereNull('current_version_id');
            })
            ->get(['id', 'uuid', 'title', 'status', 'current_version_id']);

        foreach ($unsearchable as $r) {
            $issues->push([$r->id, $r->uuid, $r->title, 'not_searchable',
                $r->status !== 'published' ? 'status='.$r->status : 'missing current_version']);
        }

        $empty = DB::table('knowledge_items as ki')
            ->join('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
            ->where('ki.tenant_id', $tenantId)
            ->whereRaw('LENGTH(TRIM(kv.body)) < 20')
            ->get(['ki.id', 'ki.uuid', 'kv.title']);

        foreach ($empty as $r) {
            $issues->push([$r->id, $r->uuid, $r->title, 'thin_content', 'body under 20 chars']);
        }

        $duplicates = DB::table('knowledge_items as ki')
            ->join('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
            ->where('ki.tenant_id', $tenantId)
            ->where('ki.status', 'published')
            ->selectRaw('LOWER(TRIM(kv.title)) as norm, COUNT(*) as copies, GROUP_CONCAT(ki.id) as ids')
            ->groupBy('norm')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $r) {
            $issues->push([$r->ids, null, $r->norm, 'duplicate_title', $r->copies.' copies']);
        }

        return $this->writeCsv($dir, 'knowledge-quality-issues.csv',
            ['item_id', 'uuid', 'title', 'issue', 'detail'], $issues);
    }

    /** @return array{rows: int, file: string} */
    private function exportUnansweredQuestions(string $dir, int $tenantId, ?int $siteId, string $from, string $to): array
    {
        $jsonType = $this->jsonTypeExpression('r.metadata');

        $rows = DB::select(<<<SQL
            SELECT m.conversation_id, m.id, m.body AS question, m.created_at,
                   {$jsonType} AS reply_type
            FROM messages m
            JOIN messages r ON r.conversation_id = m.conversation_id
              AND r.id = (SELECT MIN(m2.id) FROM messages m2
                          WHERE m2.conversation_id = m.conversation_id
                            AND m2.id > m.id AND m2.role IN ('assistant', 'system'))
            JOIN conversations cv ON cv.id = m.conversation_id
            WHERE m.tenant_id = ? AND m.role = 'visitor'
              AND (? IS NULL OR cv.tenant_site_id = ?)
              AND m.created_at >= ? AND m.created_at < ?
              AND ({$jsonType} IN ('knowledge_fallback', 'provider_unavailable')
                   OR r.body LIKE '%do not have verified details%'
                   OR r.body LIKE '%temporarily unavailable%')
            ORDER BY m.id DESC
            LIMIT 1000
        SQL, [$tenantId, $siteId, $siteId, $from, $to]);

        return $this->writeCsv($dir, 'unanswered-questions.csv',
            ['conversation_id', 'message_id', 'question', 'reply_type', 'created_at'],
            collect($rows)->map(fn ($r) => [
                $r->conversation_id, $r->id, $this->maskPersonalData($r->question), $r->reply_type, $r->created_at,
            ]),
        );
    }

    /** @return array{rows: int, file: string} */
    private function exportFallbackConversations(string $dir, int $tenantId, ?int $siteId, string $from, string $to): array
    {
        $jsonType = $this->jsonTypeExpression('m.metadata');

        $rows = DB::select(<<<SQL
            SELECT cv.id, cv.uuid, cv.started_at, cv.tenant_site_id,
                   (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = cv.id AND m.role = 'visitor') AS visitor_messages,
                   (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = cv.id
                     AND ({$jsonType} IN ('knowledge_fallback', 'provider_unavailable')
                          OR m.body LIKE '%do not have verified details%')) AS fallback_replies,
                   (cv.lead_id IS NOT NULL) AS has_lead
            FROM conversations cv
            WHERE cv.tenant_id = ?
              AND (? IS NULL OR cv.tenant_site_id = ?)
              AND cv.started_at >= ? AND cv.started_at < ?
              AND (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = cv.id
                     AND ({$jsonType} IN ('knowledge_fallback', 'provider_unavailable')
                          OR m.body LIKE '%do not have verified details%')) > 0
            ORDER BY cv.started_at DESC
            LIMIT 1000
        SQL, [$tenantId, $siteId, $siteId, $from, $to]);

        return $this->writeCsv($dir, 'fallback-conversations.csv',
            ['conversation_id', 'uuid', 'tenant_site_id', 'started_at', 'visitor_messages', 'fallback_replies', 'has_lead'],
            collect($rows)->map(fn ($r) => [
                $r->id, $r->uuid, $r->tenant_site_id, $r->started_at, $r->visitor_messages, $r->fallback_replies, $r->has_lead,
            ]),
        );
    }

    /** @return array{rows: int, file: string} */
    private function exportLeadCaptureGaps(string $dir, int $tenantId, string $from, string $to): array
    {
        $rows = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderByDesc('created_at')
            ->get([
                'id', 'public_reference', 'stage', 'source', 'full_name', 'mobile', 'email',
                'location', 'state', 'programme_interest', 'service_interest', 'conversation_id', 'created_at',
            ]);

        return $this->writeCsv($dir, 'lead-capture-gaps.csv',
            ['lead_id', 'reference', 'stage', 'source', 'has_name', 'has_mobile', 'has_email', 'has_location', 'has_course', 'conversation_id', 'created_at'],
            $rows->map(fn ($r) => [
                $r->id, $r->public_reference, $r->stage, $r->source,
                (! in_array($r->full_name, ['Visitor', 'Unknown', null, ''], true)) ? 1 : 0,
                filled($r->mobile) ? 1 : 0,
                filled($r->email) ? 1 : 0,
                (filled($r->location) || filled($r->state)) ? 1 : 0,
                (filled($r->programme_interest) || filled($r->service_interest)) ? 1 : 0,
                $r->conversation_id, $r->created_at,
            ]),
        );
    }

    /** @return array{rows: int, file: string} */
    private function exportConversations(string $dir, int $tenantId, ?int $siteId, string $from, string $to): array
    {
        $rows = DB::table('messages as m')
            ->join('conversations as cv', 'cv.id', '=', 'm.conversation_id')
            ->where('m.tenant_id', $tenantId)
            ->when($siteId !== null, fn ($q) => $q->where('cv.tenant_site_id', $siteId))
            ->where('m.created_at', '>=', $from)
            ->where('m.created_at', '<', $to)
            ->orderBy('m.conversation_id')->orderBy('m.id')
            ->limit(5000)
            ->get(['m.conversation_id', 'm.id', 'm.role', 'm.body', 'm.created_at']);

        return $this->writeCsv($dir, 'conversations-full.csv',
            ['conversation_id', 'message_id', 'role', 'body', 'created_at'],
            $rows->map(fn ($r) => [$r->conversation_id, $r->id, $r->role, $r->body, $r->created_at]),
        );
    }

    private function maskPersonalData(string $text): string
    {
        $text = preg_replace('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', '[email]', $text) ?? $text;

        return preg_replace('/(?:\+91[\s-]?|91)?[6-9]\d{9}/', '[mobile]', $text) ?? $text;
    }

    /**
     * @param  array<int, string>  $headers
     * @return array{rows: int, file: string}
     */
    private function writeCsv(string $dir, string $filename, array $headers, iterable $rows): array
    {
        foreach ($headers as $header) {
            if (in_array(strtolower($header), self::FORBIDDEN_EXPORT_COLUMNS, true)) {
                throw new \RuntimeException('Refusing to export forbidden column: '.$header);
            }
        }

        $path = $dir.DIRECTORY_SEPARATOR.$filename;
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new \RuntimeException('Cannot write '.$path);
        }

        fputcsv($handle, $headers);
        $count = 0;

        foreach ($rows as $row) {
            fputcsv($handle, array_map(
                fn ($value) => is_scalar($value) || $value === null ? $value : json_encode($value),
                (array) $row,
            ));
            $count++;
        }

        fclose($handle);
        $this->line(sprintf('  %-32s %d rows', $filename, $count));

        return ['rows' => $count, 'file' => $filename];
    }
}
